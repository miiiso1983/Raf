<?php

namespace Tests\Feature\Staging;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Servers seeded before the rename get «رف كو» in billing.legal_entity, with a history row. */
class BrandRenameTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_arabic_brand_in_settings_is_renamed_once(): void
    {
        $this->seed();
        $v = json_decode(DB::table('settings')->where('key', 'billing.legal_entity')->value('value'), true);
        $v['name']['ar'] = 'رف غو';
        DB::table('settings')->where('key', 'billing.legal_entity')->update(['value' => json_encode($v)]);

        $migration = require base_path('app/Modules/Settings/Database/Migrations/2026_12_23_000100_rename_brand_arabic_in_settings.php');
        $migration->up();
        $migration->up();

        $after = json_decode(DB::table('settings')->where('key', 'billing.legal_entity')->value('value'), true);
        $this->assertSame('رف كو', $after['name']['ar']);
        $this->assertSame('RafGo', $after['name']['en']);
        $this->assertSame(1, DB::table('settings_history')->where('key', 'billing.legal_entity')->count());
    }
}
