<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Checked every minute; each account syncs at most every five minutes (QueueMailSync::INTERVAL_MINUTES).
// The desktop app runs the scheduler itself; `composer run dev` runs it with schedule:work.
Schedule::command('mail:sync-due')->everyMinute()->withoutOverlapping();
