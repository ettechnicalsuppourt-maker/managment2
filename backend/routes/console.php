<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Enforce MXC audit screenshot retention policy automatically every day at 03:00
Schedule::command('mxc:prune-screenshots')->dailyAt('03:00');
