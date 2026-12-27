<?php

namespace App\Jobs;

use App\Actions\Mail\PushMailChanges;
use App\Exceptions\MailSignInRequired;
use App\Models\MailAccount;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Pushes an account's waiting changes. Failed attempts leave the changes queued; scheduled sync tries again.
 */
class PushMailChangesJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 50;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $accountId) {}

    public function handle(PushMailChanges $push): void
    {
        $account = MailAccount::query()->find($this->accountId);
        if ($account === null || ! $account->usesImap() || $account->status === 'demo') {
            return;
        }
        $lock = Cache::lock('imap-account:'.$this->accountId, 55);
        if (! $lock->get()) {
            self::dispatch($this->accountId)->delay(now()->addSeconds(5));

            return;
        }
        try {
            if ($push->handle($account)) {
                self::dispatch($this->accountId)->delay(now()->addSeconds(2));
            }
        } catch (MailSignInRequired) {
            // The changes wait until the user signs in again.
        } finally {
            $lock->release();
        }
    }
}
