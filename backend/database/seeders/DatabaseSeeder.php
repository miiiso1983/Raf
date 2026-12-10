<?php

namespace Database\Seeders;

use App\Modules\Access\Database\Seeders\AccessSeeder;
use App\Modules\FieldOps\Database\Seeders\SopTemplateSeeder;
use App\Modules\Marketplace\Database\Seeders\ServiceTypeSeeder;
use App\Modules\Settings\Database\Seeders\SettingsSeeder;
use App\Modules\Shared\Database\Seeders\GeoReferenceSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Reference data only — safe for every environment. Demo data lives in DemoSeeder (local/staging only). */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([GeoReferenceSeeder::class, SettingsSeeder::class, AccessSeeder::class, ServiceTypeSeeder::class, SopTemplateSeeder::class]);
        foreach ([
            ['shelf_merchandising', 'ترتيب الرفوف', 'Shelf merchandising'], ['promotion', 'الترويج', 'Promotion'],
            ['sampling', 'تذوق وعينات', 'Sampling'], ['inventory_audit', 'جرد المخزون', 'Inventory audit'],
            ['price_check', 'مراقبة الأسعار', 'Price checks'], ['expiry_audit', 'فحص الصلاحية', 'Expiry audit'],
            ['planogram', 'تطبيق البلانوغرام', 'Planogram'], ['posm', 'مواد العرض POSM', 'POSM'],
            ['mystery_shopper', 'المتسوق الخفي', 'Mystery shopper'], ['survey', 'استبيانات السوق', 'Market survey'],
        ] as [$key, $ar, $en]) {
            DB::table('skills')->insertOrIgnore(['key' => $key, 'name' => json_encode(['ar' => $ar, 'en' => $en], JSON_UNESCAPED_UNICODE)]);
        }
    }
}
