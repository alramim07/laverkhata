<?php

declare(strict_types=1);

use App\Jobs\CheckLicense;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduler (cPanel: one cron entry runs `schedule:run` every minute)
|--------------------------------------------------------------------------
|
| Heavy work runs here / in the database queue, never inside a web
| request and never via Redis (shared hosting has none):
|
|  - queue:work --stop-when-empty every minute drains the database
|    queue (invoice SMS, license checks). --max-time keeps a single
|    run inside the minute so the next cron tick is not blocked;
|    withoutOverlapping stops two workers running at once.
|  - The license recheck is queued hourly; LicenseService itself
|    only calls the admin site when the cached status is due, and
|    requests only ever read the cache.
|  - Cleanup prunes expired Sanctum tokens and old failed jobs.
|
| Local fallback: with QUEUE_CONNECTION=sync and no cron, queued
| jobs run after the response instead; scheduled tasks simply do
| not run until `php artisan schedule:run` is called.
|
| NOTE: `backup:run` currently requires --store=<id> and its backup
| content is a placeholder, so the scheduled backup below does not
| yet produce a real backup. Fix the backup command before relying
| on it; it is kept scheduled so the slot and timing are in place.
*/

Schedule::command('queue:work --stop-when-empty --max-time=55 --tries=3')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->onOneServer();

Schedule::job(new CheckLicense('check'))
    ->hourly()
    ->withoutOverlapping(30)
    ->onOneServer();

Schedule::command('backup:run')->daily()->at('02:00')->withoutOverlapping(120)->onOneServer();
Schedule::command('integrity:verify')->daily()->at('03:00')->withoutOverlapping(120)->onOneServer();
Schedule::command('sql:safety')->weekly()->withoutOverlapping(60)->onOneServer();
Schedule::command('stock:reconcile')->daily()->at('04:00')->withoutOverlapping(120)->onOneServer();

// Cleanup: expired API tokens daily, failed jobs older than 7 days weekly.
Schedule::command('sanctum:prune-expired --hours=24')->daily()->at('04:30')->onOneServer();
Schedule::command('queue:prune-failed --hours=168')->weekly()->onOneServer();
