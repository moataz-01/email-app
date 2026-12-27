<?php

namespace App\Services\Mail;

use App\Contracts\NewMailNotifier;
use App\Models\MailAccount;
use App\Models\MailMessage;
use Illuminate\Http\Client\ConnectionException;
use Native\Desktop\Notification;

/** Shows a system notification in the desktop app. The browser workspace has none. */
class DesktopNewMailNotifier implements NewMailNotifier
{
    public function notify(MailAccount $account, int $count, MailMessage $latest): void
    {
        if (! config('nativephp-internal.running')) {
            return;
        }
        $notification = $count === 1
            ? Notification::new()->title($latest->from_name ?: ($latest->from_email ?: 'New message'))->message($latest->subject ?: '(no subject)')
            : Notification::new()->title($account->name ?: $account->email)->message("{$count} new messages");
        try {
            $notification->show();
        } catch (ConnectionException $exception) {
            // The mail is saved either way; a missed notification must not fail the sync.
            report($exception);
        }
    }
}
