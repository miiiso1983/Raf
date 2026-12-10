<?php

namespace App\Modules\Marketplace\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Service types (MDP §10). Reference data; safe in every environment. */
class ServiceTypeSeeder extends Seeder
{
    public const TYPES = [
        ['shelf_merchandising', 'ترتيب الرفوف', 'Shelf merchandising'],
        ['promotion', 'ترويج ومبيعات', 'Promotion'],
        ['sampling', 'تذوق وعينات', 'Sampling'],
        ['inventory_audit', 'جرد المخزون', 'Inventory audit'],
        ['price_check', 'مراقبة الأسعار', 'Price check'],
        ['expiry_audit', 'فحص الصلاحية', 'Expiry audit'],
        ['planogram', 'تطبيق البلانوغرام', 'Planogram compliance'],
        ['posm_installation', 'تركيب مواد العرض', 'POSM installation'],
        ['mystery_shopping', 'المتسوق الخفي', 'Mystery shopping'],
        ['market_survey', 'استبيان السوق', 'Market survey'],
        ['other', 'أخرى', 'Other'],
    ];

    public function run(): void
    {
        foreach (self::TYPES as [$key, $ar, $en]) {
            DB::table('service_types')->insertOrIgnore(['key' => $key, 'name' => json_encode(['ar' => $ar, 'en' => $en], JSON_UNESCAPED_UNICODE)]);
        }
    }
}
