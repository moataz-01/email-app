<?php

namespace App\Jobs;

use App\Actions\Mail\AnnounceNewMail;
use App\Actions\Mail\SyncImapMailbox;
use App\Exceptions\MailSignInRequired;
use App\Models\Mailbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncImapMailboxJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 50;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $mailboxId) {}

    public function handle(SyncImapMailbox $sync, AnnounceNewMail $announce): void
    {
        $mailbox = Mailbox::query()->find($this->mailboxId);
        if ($mailbox === null) {
            return;
        }
        $lock = Cache::lock('imap-account:'.$mailbox->mail_account_id, 55);
        if (! $lock->get()) {
            self::dispatch($this->mailboxId)->delay(now()->addSeconds(5));

            return;
        }
        try {
            $previousSync = $mailbox->account->last_synced_at;
            if ($sync->handle($mailbox)) {
                self::dispatch($this->mailboxId)->delay(now()->addSeconds(2));
            }
            $announce->handle($mailbox->account, $previousSync);
        } catch (MailSignInRequired $exception) {
            // Retrying cannot help until the user signs in again.
            $mailbox->account->update(['sync_status' => 'failed', 'sync_error' => $exception->getMessage()]);
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $account = Mailbox::query()->find($this->mailboxId)?->account;
        $account?->update([
            'sync_status' => 'failed',
            'sync_error' => 'Could not sync an IMAP folder. Check the account connection and try again.',
        ]);
    }
}
