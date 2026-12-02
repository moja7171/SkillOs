<?php

use App\Http\Controllers\OpsController;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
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

/*
 * Proof that the host's cron really fires every minute, for a host without a terminal:
 * /_ops/health?token=… shows how long ago this last ran (DECISIONS.md §78.4).
 */
Schedule::call(fn () => Cache::forever(OpsController::HEARTBEAT_KEY, now()->getTimestamp()))
    ->name('scheduler:heartbeat')
    ->everyMinute();
