<?php

namespace App\Jobs;

use App\Actions\Mail\AnnounceNewMail;
use App\Actions\Mail\SyncPop3Mailbox;
use App\Models\MailAccount;
use App\Services\Mail\Imap\Exceptions\ImapConnectionException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Downloads one batch of a POP3 account's new mail, then queues itself again until the inbox is up to date.
 */
class SyncPop3AccountJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 50;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $accountId) {}

    public function handle(SyncPop3Mailbox $sync, AnnounceNewMail $announce): void
    {
        // A POP3 server allows one session per mailbox, so batches for an account never overlap.
        $lock = Cache::lock('pop3-account:'.$this->accountId, 55);
        if (! $lock->get()) {
            self::dispatch($this->accountId)->delay(now()->addSeconds(5));

            return;
        }
        try {
            $account = MailAccount::query()->find($this->accountId);
            if ($account === null) {
                return;
            }
            $previousSync = $account->last_synced_at;
            if ($sync->handle($account)) {
                self::dispatch($this->accountId)->delay(now()->addSeconds(2));
            }
            $announce->handle($account, $previousSync);
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $reason = $exception instanceof ImapConnectionException
            ? $exception->reason()->summary()
            : 'Check the account connection and try again.';

        MailAccount::query()->whereKey($this->accountId)->update([
            'sync_status' => 'failed',
            'sync_error' => "Could not download mail over POP3. {$reason}",
        ]);
    }
}
