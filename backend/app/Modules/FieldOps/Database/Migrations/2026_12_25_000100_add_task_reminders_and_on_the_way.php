<?php

use App\Modules\Settings\Services\Settings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** ADR-070: reminders before the start of a booking, and the worker's "on my way" signal. */
return new class extends Migration
{
    /** Also in SettingsSeeder; inserted here because servers that are already seeded never run the seeder again. */
    private const SETTINGS = ['attendance.reminder_first_min' => 1440, 'attendance.reminder_second_min' => 120, 'attendance.on_the_way_window_min' => 180];

    public function up(): void
    {
        Schema::table('assignments', function (Blueprint $t) {
            $t->dateTime('on_the_way_at')->nullable();
            $t->unsignedInteger('reminded_before_min')->nullable();   // the closest reminder already sent, in minutes before the start
        });
        foreach (self::SETTINGS as $key => $minutes) {
            DB::table('settings')->insertOrIgnore([
                'key' => $key, 'value' => json_encode($minutes), 'value_type' => 'int', 'status' => 'proposed', 'category' => 'attendance',
                'allows_org_override' => false, 'is_financial' => false, 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        app(Settings::class)->flush();   // settings are cached for good; without this the new keys look undefined
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', array_keys(self::SETTINGS))->delete();
        app(Settings::class)->flush();
        Schema::table('assignments', fn (Blueprint $t) => $t->dropColumn(['on_the_way_at', 'reminded_before_min']));
    }
};
