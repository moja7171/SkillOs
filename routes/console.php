<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * The shared host disables proc_open(), and Schedule::command() runs each task as a child
 * process, so it would fail there; closures run in-process (DECISIONS.md §78.3). The host's
 * cron runs `php artisan schedule:run` every minute (README, «Cron»).
 */
Schedule::call(fn () => Artisan::call('review:send-reminders'))
    ->name('review:send-reminders')
    ->everyMinute()
    ->withoutOverlapping();
