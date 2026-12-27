<?php

namespace App\Console\Commands;

use App\Actions\Mail\QueueMailSync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mail:sync-due')]
#[Description('Queue mail sync for accounts due for a refresh, and send waiting changes to IMAP servers')]
class SyncDueMail extends Command
{
    public function handle(QueueMailSync $queue): int
    {
        $queue->due();

        return self::SUCCESS;
    }
}
