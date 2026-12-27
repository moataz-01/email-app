<?php

namespace App\Actions\Mail;

use App\Jobs\PushMailChangesJob;
use App\Jobs\SyncImapAccountJob;
use App\Jobs\SyncPop3AccountJob;
use App\Models\MailAccount;
use Illuminate\Support\Facades\DB;

/**
 * Queues mail sync for IMAP and POP3 accounts. Nothing here contacts a mail server; queued jobs do.
 */
class QueueMailSync
{
    /** Accounts sync at most this often unless the user asks. */
    public const INTERVAL_MINUTES = 5;

    /** Queues one account, unless a sync for it is already under way. Periodic requests also wait for the interval. */
    public function handle(MailAccount $account, bool $manual): void
    {
        DB::transaction(function () use ($account, $manual): void {
            $locked = MailAccount::query()->lockForUpdate()->find($account->id);
            if ($locked === null) {
                return;
            }
            $recentlyRequested = $locked->last_sync_requested_at?->isAfter(now()->subMinutes(self::INTERVAL_MINUTES)) ?? false;
            if ($recentlyRequested && (! $manual || in_array($locked->sync_status, ['syncing', 'queued'], true))) {
                return;
            }
            $locked->update(['sync_status' => 'queued', 'sync_error' => null, 'last_sync_requested_at' => now()]);
            if ($locked->usesPop3()) {
                SyncPop3AccountJob::dispatch($locked->id)->afterCommit();
            } else {
                SyncImapAccountJob::dispatch($locked->id)->afterCommit();
            }
        });
    }

    /**
     * Queues every account due for its periodic sync, and sends changes that are still waiting for an IMAP server
     * (for example because it could not be reached when they were made).
     */
    public function due(): void
    {
        $accounts = MailAccount::query()->syncable()->where('status', '!=', 'needs_sign_in')->get();
        foreach ($accounts as $account) {
            $this->handle($account, false);
            if ($account->usesImap() && $account->pendingChanges()->exists()) {
                PushMailChangesJob::dispatch($account->id);
            }
        }
    }
}
