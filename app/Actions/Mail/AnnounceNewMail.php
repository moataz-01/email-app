<?php

namespace App\Actions\Mail;

use App\Contracts\NewMailNotifier;
use App\Models\MailAccount;
use App\Models\MailMessage;
use Carbon\CarbonInterface;

/**
 * Announces unread Inbox mail that a sync brought in, once the sync of the whole account has finished.
 * The first sync of an account announces nothing, because everything in it would count as new.
 */
class AnnounceNewMail
{
    public function __construct(private NewMailNotifier $notifier) {}

    /** @param CarbonInterface|null $previousSync When the account's previous sync finished, read before this one ran. */
    public function handle(MailAccount $account, ?CarbonInterface $previousSync): void
    {
        $finished = $account->last_synced_at;
        if ($previousSync === null || $finished === null || ! $finished->greaterThan($previousSync)) {
            return;
        }
        $newMail = MailMessage::query()->where('mail_account_id', $account->id)->where('is_read', false)
            ->where('created_at', '>', $previousSync)
            ->whereHas('mailboxes', fn ($mailboxes) => $mailboxes->where('kind', 'inbox'));
        $latest = (clone $newMail)->latest('received_at')->latest('id')->first();
        if ($latest !== null) {
            $this->notifier->notify($account, $newMail->count(), $latest);
        }
    }
}
