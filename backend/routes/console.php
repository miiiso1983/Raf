<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;

// RafGo schedule (run `php artisan schedule:work` locally; a single scheduler instance in each environment).
Schedule::command('rafgo:marketplace:tick')->everyMinute()->withoutOverlapping();
Schedule::command('rafgo:tasks:generate-recurring')->hourly()->withoutOverlapping();
Schedule::command('rafgo:audit:verify')->dailyAt('03:00')->timezone('Asia/Baghdad');
