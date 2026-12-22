<?php

use App\Modules\Settings\Database\Seeders\SettingsSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Servers are seeded once, so the new payment-record settings (ADR-072) are added here; the seeder never overwrites existing values. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('settings')->exists()) {
            app(SettingsSeeder::class)->run();
        }
    }

    public function down(): void {}
};
