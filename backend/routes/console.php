<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Enforce weekly MXC audit screenshot retention policy every Sunday at 03:00 AM
Schedule::command('mxc:prune-screenshots --source=scheduled')
    ->weeklyOn(0, '03:00')
    ->timezone(config('app.timezone', 'UTC'));
