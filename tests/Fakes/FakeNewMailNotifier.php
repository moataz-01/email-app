<?php

namespace Tests\Fakes;

use App\Contracts\NewMailNotifier;
use App\Models\MailAccount;
use App\Models\MailMessage;

class FakeNewMailNotifier implements NewMailNotifier
{
    /** @var list<array{account: int, count: int, latest: int}> */
    public array $notifications = [];

    public function notify(MailAccount $account, int $count, MailMessage $latest): void
    {
        $this->notifications[] = ['account' => $account->id, 'count' => $count, 'latest' => $latest->id];
    }
}
