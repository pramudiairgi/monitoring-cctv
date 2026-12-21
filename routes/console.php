<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$checkInterval = (int) config('services.streams.check_interval_seconds', 20);
$checkEvent = Schedule::command('cameras:check-status')->withoutOverlapping();

match (true) {
    $checkInterval <= 1 => $checkEvent->everySecond(),
    $checkInterval <= 2 => $checkEvent->everyTwoSeconds(),
    $checkInterval <= 5 => $checkEvent->everyFiveSeconds(),
    $checkInterval <= 10 => $checkEvent->everyTenSeconds(),
    $checkInterval <= 15 => $checkEvent->everyFifteenSeconds(),
    $checkInterval <= 20 => $checkEvent->everyTwentySeconds(),
    $checkInterval <= 30 => $checkEvent->everyThirtySeconds(),
    default => $checkEvent->everyMinute(),
};

Schedule::command('telemetry:prune --hours=6')->hourly()->withoutOverlapping();
Schedule::command('patrol:alert')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('patrol:prune --days=7')->daily()->withoutOverlapping();
