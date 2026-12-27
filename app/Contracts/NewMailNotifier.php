<?php

namespace App\Contracts;

use App\Models\MailAccount;
use App\Models\MailMessage;

interface NewMailNotifier
{
    /** Tells the user that an account received new mail; `$latest` is the newest of `$count` messages. */
    public function notify(MailAccount $account, int $count, MailMessage $latest): void;
}
