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
// Phase 4: monthly commission invoices for the previous month (FINANCIAL_RULES §7) and the daily overdue flag (§4.4).
Schedule::command('rafgo:billing:run')->monthlyOn(1, '02:00')->timezone('Asia/Baghdad')->withoutOverlapping();
Schedule::command('rafgo:finance:daily')->dailyAt('00:10')->timezone('Asia/Baghdad')->withoutOverlapping();
Schedule::command('rafgo:audit:verify')->dailyAt('03:00')->timezone('Asia/Baghdad');
// Phase 5: approval deadlines (escalate once, then expire) and the KPI summary table for reports.
Schedule::command('rafgo:approvals:sweep')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('rafgo:reports:refresh')->hourlyAt(20)->withoutOverlapping();
// Phase 6: ratings reveal, reliability and levels, dispute closing, referral qualification, risk detectors.
Schedule::command('rafgo:trust:sweep')->everyThirtyMinutes()->withoutOverlapping();
