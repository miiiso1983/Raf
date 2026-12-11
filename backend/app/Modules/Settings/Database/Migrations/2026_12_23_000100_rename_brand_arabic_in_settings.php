<?php

use App\Modules\Settings\Services\Settings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Owner decision 2026-12-11: the Arabic brand name is «رف كو». Already-seeded servers get the billing entity renamed, with history. */
return new class extends Migration
{
    public function up(): void
    {
        $raw = DB::table('settings')->where('key', 'billing.legal_entity')->value('value');
        $value = $raw ? json_decode($raw, true) : null;
        if (! is_array($value) || ($value['name']['ar'] ?? null) !== 'رف غو') {
            return;
        }
        $value['name']['ar'] = 'رف كو';
        app(Settings::class)->set('billing.legal_entity', $value, 'Arabic brand name changed to رف كو (owner decision)');
    }

    public function down(): void {}
};
