<?php

namespace App\Jobs;

use App\Exceptions\MailSignInRequired;
use App\Models\MailAccount;
use App\Models\Mailbox;
use App\Models\MailMessage;
use App\Models\MailSyncState;
use App\Services\Mail\Imap\Exceptions\ImapProtocolException;
use App\Services\Mail\Imap\RawImapClient;
use App\Services\Mail\MailServerConnections;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class SyncImapAccountJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 50;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $accountId) {}

    public function handle(MailServerConnections $connections, RawImapClient $client): void
    {
        Cache::lock('imap-account:'.$this->accountId, 55)->block(2, function () use ($connections, $client): void {
            $account = MailAccount::query()->find($this->accountId);
            if ($account === null || ! $account->usesImap() || $account->status === 'demo') {
                return;
            }
            try {
                $settings = $connections->imap($account);
            } catch (MailSignInRequired $exception) {
                // Retrying cannot help until the user signs in again.
                $account->update(['sync_status' => 'failed', 'sync_error' => $exception->getMessage()]);

                return;
            }
            $client->open($settings);
            try {
                $remote = $client->listMailboxes(5.0);
            } finally {
                $client->close();
            }
            if ($remote === [] && $account->mailboxes()->exists()) {
                throw new ImapProtocolException;
            }
            $mailboxIds = DB::transaction(function () use ($account, $remote): array {
                $ids = [];
                foreach ($remote as $folder) {
                    $mailbox = Mailbox::query()->updateOrCreate(
                        ['mail_account_id' => $account->id, 'provider_id' => $folder['name']],
                        ['name' => $folder['name'], 'kind' => $folder['kind']],
                    );
                    $ids[] = $mailbox->id;
                    $state = MailSyncState::query()->where('mail_account_id', $account->id)
                        ->where('scope', 'mailbox:'.$mailbox->id)->first();
                    if ($state !== null) {
                        $cursor = json_decode($state->cursor ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                        if (($cursor['mime_version'] ?? 0) < 1) {
                            $cursor['backfill'] = max((int) ($cursor['backfill'] ?? 0), (int) ($cursor['high'] ?? 0));
                            $cursor['mime_version'] = 1;
                        }
                        $cursor['scan'] = 1;
                        $state->update(['cursor' => json_encode($cursor, JSON_THROW_ON_ERROR), 'last_synced_at' => null]);
                    }
                }
                Mailbox::query()->where('mail_account_id', $account->id)->whereNotIn('id', $ids)->delete();
                MailMessage::query()->where('mail_account_id', $account->id)->whereDoesntHave('mailboxes')->delete();
                $account->update([
                    'sync_status' => $ids === [] ? 'synced' : 'syncing',
                    'sync_error' => null,
                    'last_synced_at' => $ids === [] ? now() : $account->last_synced_at,
                ]);

                return $ids;
            });
            foreach ($mailboxIds as $mailboxId) {
                SyncImapMailboxJob::dispatch($mailboxId);
            }
        });
    }

    public function failed(?Throwable $exception): void
    {
        MailAccount::query()->whereKey($this->accountId)->update([
            'sync_status' => 'failed',
            'sync_error' => 'Could not discover IMAP folders. Check the account connection and try again.',
        ]);
    }
}
