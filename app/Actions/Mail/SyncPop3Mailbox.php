<?php

namespace App\Actions\Mail;

use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\MailMessage;
use App\Services\Mail\Imap\Exceptions\ImapConnectionException;
use App\Services\Mail\Imap\ImapMessageParser;
use App\Services\Mail\MailServerConnections;
use App\Services\Mail\Pop3\RawPop3Client;
use Illuminate\Support\Facades\DB;

/**
 * Downloads a POP3 account's new messages into a local Inbox, one bounded batch per session.
 *
 * Letter keeps every message it downloads, even after it leaves the server. It removes server copies only when the
 * user chose a number of days, only for messages it saved at least that long ago, and only through DELE and QUIT.
 */
class SyncPop3Mailbox
{
    private const MAX_BATCH_MESSAGES = 20;

    private const MAX_BATCH_BYTES = 20_971_520;

    /** Stop starting downloads well before the socket's 40-second connection budget runs out. */
    private const MAX_DOWNLOAD_SECONDS = 25;

    private const MAX_DELETIONS = 500;

    private const READ_TIMEOUT = 20.0;

    public function __construct(
        private MailServerConnections $connections,
        private RawPop3Client $client,
        private ImapMessageParser $parser,
        private StoreSyncedMessage $store,
    ) {}

    /** Download the next batch of new messages. Returns true when more remain. */
    public function handle(MailAccount $account): bool
    {
        if (! $account->usesPop3() || $account->status === 'demo') {
            return false;
        }
        $settings = $this->connections->pop3($account);
        $inbox = Mailbox::query()->firstOrCreate(
            ['mail_account_id' => $account->id, 'provider_id' => 'INBOX'],
            ['name' => 'Inbox', 'kind' => 'inbox'],
        );
        $account->update(['sync_status' => 'syncing', 'sync_error' => null]);

        $this->client->open($settings);
        try {
            $uniqueIds = $this->client->uniqueIds(self::READ_TIMEOUT);
            $sizes = $this->client->sizes(self::READ_TIMEOUT);
            $deleted = $this->deletedInLetter($account, $uniqueIds);
            $pending = $this->pendingDownloads($account, $uniqueIds, $sizes, $deleted);
            $downloaded = $this->download($inbox, $pending);
            $marked = $this->markExpiredServerCopies($account, $uniqueIds, $deleted);
            try {
                $this->client->quit(5.0);
            } catch (ImapConnectionException $exception) {
                // Downloads are already saved; only deletions depend on a clean goodbye.
                if ($marked > 0) {
                    throw $exception;
                }
            }
        } finally {
            $this->client->close();
        }

        $more = count($pending) > $downloaded;
        if (! $more) {
            $account->update(['sync_status' => 'synced', 'last_synced_at' => now(), 'sync_error' => null]);
        }

        return $more;
    }

    /**
     * Messages not yet saved and small enough to download, newest first.
     *
     * @param  array<int, string>  $uniqueIds
     * @param  array<int, int>  $sizes
     * @param  array<string, true>  $deleted  Provider IDs the user deleted for good in Letter.
     * @return array<int, string>
     */
    private function pendingDownloads(MailAccount $account, array $uniqueIds, array $sizes, array $deleted): array
    {
        $saved = MailMessage::query()->where('mail_account_id', $account->id)->toBase()->pluck('provider_id')->flip();
        $pending = array_filter(
            $uniqueIds,
            fn (string $uniqueId, int $number): bool => ! $saved->has($this->providerId($uniqueId))
                && ! isset($deleted[$this->providerId($uniqueId)])
                && ($sizes[$number] ?? 0) <= RawPop3Client::MAX_MESSAGE_BYTES,
            ARRAY_FILTER_USE_BOTH,
        );
        krsort($pending, SORT_NUMERIC);

        return $pending;
    }

    /**
     * Save each message as soon as it arrives, so a dropped connection keeps the batch's progress.
     *
     * @param  array<int, string>  $pending
     */
    private function download(Mailbox $inbox, array $pending): int
    {
        $downloaded = 0;
        $bytes = 0;
        $startedAt = hrtime(true);
        foreach ($pending as $number => $uniqueId) {
            if ($downloaded >= self::MAX_BATCH_MESSAGES || $bytes >= self::MAX_BATCH_BYTES
                || (hrtime(true) - $startedAt) / 1_000_000_000 > self::MAX_DOWNLOAD_SECONDS) {
                break;
            }
            $raw = $this->client->retrieve($number, self::READ_TIMEOUT);
            $parsed = $this->parser->parse($raw);
            DB::transaction(fn () => $this->store->handle($inbox, $this->providerId($uniqueId), $parsed, isRead: false, isStarred: false));
            $downloaded++;
            $bytes += strlen($raw);
        }

        return $downloaded;
    }

    /**
     * Mark for deletion the server copies of messages Letter saved at least the chosen number of days ago,
     * and of messages the user deleted for good in Letter.
     *
     * @param  array<int, string>  $uniqueIds
     * @param  array<string, true>  $deleted
     */
    private function markExpiredServerCopies(MailAccount $account, array $uniqueIds, array $deleted): int
    {
        $days = $account->pop3_delete_after_days;
        if ($days === null) {
            return 0;
        }
        $expired = MailMessage::query()->where('mail_account_id', $account->id)
            ->where('created_at', '<=', now()->subDays($days))
            ->toBase()->pluck('provider_id')->flip()->all() + $deleted;

        $marked = 0;
        foreach ($uniqueIds as $number => $uniqueId) {
            if ($marked >= self::MAX_DELETIONS) {
                break;
            }
            if (isset($expired[$this->providerId($uniqueId)])) {
                $this->client->delete($number, 5.0);
                $marked++;
            }
        }

        return $marked;
    }

    /**
     * Messages the user deleted for good in Letter that are still on the server. Records of messages
     * that have left the server are no longer needed and are removed.
     *
     * @param  array<int, string>  $uniqueIds
     * @return array<string, true>
     */
    private function deletedInLetter(MailAccount $account, array $uniqueIds): array
    {
        $onServer = array_flip(array_map($this->providerId(...), $uniqueIds));
        $deleted = [];
        $gone = [];
        foreach (DB::table('mail_deleted_messages')->where('mail_account_id', $account->id)->get(['id', 'provider_id']) as $record) {
            if (isset($onServer[$record->provider_id])) {
                $deleted[$record->provider_id] = true;
            } else {
                $gone[] = $record->id;
            }
        }
        foreach (array_chunk($gone, 500) as $ids) {
            DB::table('mail_deleted_messages')->whereIn('id', $ids)->delete();
        }

        return $deleted;
    }

    private function providerId(string $uniqueId): string
    {
        return 'pop3:'.$uniqueId;
    }
}
