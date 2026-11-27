<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Keeps the retention promise in the consent text (ADR-013). Needs the scheduler to be triggered:
// `php artisan schedule:run` every minute (Windows Task Scheduler, see docs/web-programming/install.md),
// or `php artisan schedule:work` in a terminal. Running hirenote:purge-audio by hand does the same.
// Hourly, not nightly: a laptop is usually off at night, and a run with nothing due costs one query.
Schedule::command('hirenote:purge-audio')->hourly()->withoutOverlapping();
