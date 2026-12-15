<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Webhooks can be lost, so every 30 seconds we ask Pixelforge about any generation
// we haven't heard from in a while. Needs `php artisan schedule:work` (or a cron entry).
// The lock expires after 5 minutes (a run takes far less), so a scheduler that is killed
// mid-run pauses reconciling for minutes, not for the default 24 hours.
Schedule::command('generations:reconcile')->everyThirtySeconds()->withoutOverlapping(5);
