<?php

namespace App\Actions\Mail;

use App\Jobs\SyncImapMailboxJob;
use App\Models\MailAccount;
use App\Models\MailMessage;
use App\Models\MailPendingChange;
use App\Services\Mail\Imap\Exceptions\ImapCommandRejectedException;
use App\Services\Mail\Imap\Exceptions\ImapConnectionException;
use App\Services\Mail\Imap\RawImapClient;
use App\Services\Mail\MailServerConnections;
use Illuminate\Support\Facades\DB;

/**
 * Sends changes made in Letter to the IMAP server, oldest first. A change leaves the queue once the server
 * accepts or refuses it; while the server cannot be reached, it waits for the next attempt.
 */
class PushMailChanges
{
    private const BATCH_SIZE = 100;

    /** A change that keeps failing for reasons other than a refusal is given up after this many tries. */
    private const MAX_ATTEMPTS = 10;

    private const TIMEOUT = 10.0;

    public function __construct(
        private MailServerConnections $connections,
        private RawImapClient $client,
    ) {}

    /** @return bool Whether more changes wait after this batch. */
    public function handle(MailAccount $account): bool
    {
        $changes = $account->pendingChanges()->with(['mailbox', 'target'])->orderBy('id')->limit(self::BATCH_SIZE + 1)->get();
        if ($changes->isEmpty()) {
            return false;
        }
        $more = $changes->count() > self::BATCH_SIZE;

        $this->client->open($this->connections->imap($account));
        try {
            $openFolder = null;
            $openFolderValidity = null;
            foreach ($changes->take(self::BATCH_SIZE) as $change) {
                if ($openFolder !== $change->mailbox_id) {
                    $openFolder = $change->mailbox_id;
                    try {
                        $openFolderValidity = $this->client->select($change->mailbox->provider_id, self::TIMEOUT)['uid_validity'];
                    } catch (ImapCommandRejectedException) {
                        $openFolderValidity = null;
                    }
                }
                if ($openFolderValidity !== $change->uid_validity) {
                    // The folder is gone or was recreated, so its UIDs now name other messages, or none.
                    $this->drop($change);

                    continue;
                }
                try {
                    $this->apply($change);
                    $change->delete();
                } catch (ImapCommandRejectedException) {
                    $this->drop($change);
                } catch (ImapConnectionException $exception) {
                    $change->increment('attempts');
                    if ($change->attempts >= self::MAX_ATTEMPTS) {
                        $this->drop($change);
                    }

                    throw $exception;
                }
            }
        } finally {
            $this->client->close();
        }

        return $more;
    }

    private function apply(MailPendingChange $change): void
    {
        match ($change->action) {
            'mark_read' => $this->client->storeFlags($change->uid, true, ['\\Seen'], self::TIMEOUT),
            'mark_unread' => $this->client->storeFlags($change->uid, false, ['\\Seen'], self::TIMEOUT),
            'star' => $this->client->storeFlags($change->uid, true, ['\\Flagged'], self::TIMEOUT),
            'unstar' => $this->client->storeFlags($change->uid, false, ['\\Flagged'], self::TIMEOUT),
            'delete' => $this->client->deleteMessage($change->uid, self::TIMEOUT),
            'move' => $this->moved($change, $this->client->moveMessage($change->uid, (string) $change->target?->provider_id, self::TIMEOUT)),
            default => null,
        };
    }

    /**
     * Gives the local copy of a moved message its identity in the new folder. Without one from the server,
     * the local copy is removed and the next sync of that folder downloads the message there.
     *
     * @param  array{uid_validity: string, uid: string}|null  $copied
     */
    private function moved(MailPendingChange $change, ?array $copied): void
    {
        $message = $this->localMessage($change);
        if ($message === null || $change->target_mailbox_id === null) {
            return;
        }
        if ($copied === null) {
            $message->delete();
            SyncImapMailboxJob::dispatch($change->target_mailbox_id);

            return;
        }
        DB::transaction(function () use ($message, $change, $copied): void {
            $message->update(['provider_id' => "imap:{$change->target_mailbox_id}:{$copied['uid_validity']}:{$copied['uid']}"]);
            DB::table('mailbox_messages')->where('mailbox_id', $change->target_mailbox_id)->where('mail_message_id', $message->id)
                ->update(['uid' => $copied['uid'], 'uid_validity' => $copied['uid_validity']]);
        });
    }

    /** Removes a change the server will not take. A move that did not happen puts the local copy back. */
    private function drop(MailPendingChange $change): void
    {
        $message = $change->action === 'move' ? $this->localMessage($change) : null;
        DB::transaction(function () use ($change, $message): void {
            if ($message !== null && $change->target_mailbox_id !== null) {
                DB::table('mailbox_messages')->where('mailbox_id', $change->target_mailbox_id)
                    ->where('mail_message_id', $message->id)->whereNull('uid')->delete();
                DB::table('mailbox_messages')->insertOrIgnore([
                    'mail_account_id' => $change->mail_account_id, 'mailbox_id' => $change->mailbox_id,
                    'mail_message_id' => $message->id, 'uid' => $change->uid, 'uid_validity' => $change->uid_validity,
                ]);
            }
            $change->delete();
        });
    }

    private function localMessage(MailPendingChange $change): ?MailMessage
    {
        return MailMessage::query()->where('mail_account_id', $change->mail_account_id)
            ->where('provider_id', "imap:{$change->mailbox_id}:{$change->uid_validity}:{$change->uid}")->first();
    }
}
