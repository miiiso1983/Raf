<?php

namespace App\Modules\FieldOps\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The platform starter templates (REQ-SOP-007, plus the per-product shelf condition check), published as version 1. Organizations copy and adapt them. */
class SopTemplateSeeder extends Seeder
{
    /** Asked once for every product on the task; feeds the shelf condition report. */
    public const PER_PRODUCT = 'shelf_condition';

    public function run(): void
    {
        foreach ($this->templates() as [$key, $ar, $en, $service, $fields, $alerts]) {
            if (DB::table('sop_templates')->whereNull('organization_id')->where('key', $key)->exists()) {
                continue;
            }
            $schema = ['sections' => [
                ['key' => 'arrival', 'title' => ['ar' => 'عند الوصول', 'en' => 'On arrival'], 'fields' => [self::photo('before_photos', 'صور قبل العمل', 'Photos before work', 'before')]],
                ['key' => 'work', 'title' => ['ar' => 'العمل', 'en' => 'The work'], 'fields' => $fields] + ($key === self::PER_PRODUCT ? ['repeat' => 'products'] : []),
                ['key' => 'finish', 'title' => ['ar' => 'عند الانتهاء', 'en' => 'When finished'], 'fields' => [
                    self::photo('after_photos', 'صور بعد العمل', 'Photos after work', 'after'),
                    self::f('notes', 'text', 'ملاحظات', 'Notes', false, ['max_length' => 1000]),
                ]],
            ], 'alerts' => $alerts];
            $templateId = DB::table('sop_templates')->insertGetId([
                'ulid' => (string) Str::ulid(), 'organization_id' => null, 'key' => $key, 'name' => json_encode(['ar' => $ar, 'en' => $en], JSON_UNESCAPED_UNICODE),
                'service_type_id' => DB::table('service_types')->where('key', $service)->value('id'), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $versionId = DB::table('sop_versions')->insertGetId([
                'ulid' => (string) Str::ulid(), 'sop_template_id' => $templateId, 'version' => 1, 'schema' => json_encode($schema, JSON_UNESCAPED_UNICODE),
                'status' => 'published', 'schema_hash' => hash('sha256', json_encode($schema, JSON_UNESCAPED_UNICODE)), 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('sop_templates')->where('id', $templateId)->update(['latest_version_id' => $versionId]);
        }
    }

    private static function f(string $key, string $type, string $ar, string $en, bool $required = true, array $extra = []): array
    {
        return ['key' => $key, 'type' => $type, 'label' => ['ar' => $ar, 'en' => $en], 'required' => $required] + $extra;
    }

    private static function photo(string $key, string $ar, string $en, string $category, int $min = 1): array
    {
        return self::f($key, 'photo', $ar, $en, true, ['category' => $category, 'min_count' => $min, 'max_count' => 6]);
    }

    private static function opts(array $pairs): array
    {
        return array_map(fn ($v, $l) => ['value' => $v, 'label' => ['ar' => $l[0], 'en' => $l[1]]], array_keys($pairs), $pairs);
    }

    private function templates(): array
    {
        $yes = fn ($k, $ar, $en) => self::f($k, 'yes_no', $ar, $en);
        $level = self::opts(['full' => ['ممتلئ', 'Full'], 'partial' => ['جزئي', 'Partial'], 'empty' => ['فارغ', 'Empty']]);

        return [
            [self::PER_PRODUCT, 'فحص حالة الرف', 'Shelf condition check', 'inventory_audit', [
                $yes('product_available', 'هل المنتج متوفر على الرف؟', 'Product on shelf?'),
                self::f('stock_level', 'single_choice', 'مستوى المخزون على الرف', 'Shelf stock level', true, ['options' => $level, 'show_if' => ['field' => 'product_available', 'equals' => true]]),
                self::f('shelf_price', 'currency', 'سعر الرف (د.ع)', 'Shelf price (IQD)', true, ['min' => 0, 'show_if' => ['field' => 'product_available', 'equals' => true]]),
            ], [['key' => 'out_of_stock', 'field' => 'product_available', 'op' => 'eq', 'value' => false, 'severity' => 'high', 'message' => ['ar' => 'المنتج غير متوفر', 'en' => 'Out of stock']]]],
            ['merchandising', 'ترتيب الرفوف', 'Merchandising', 'shelf_merchandising', [
                self::f('shelf_checklist', 'checklist', 'خطوات الترتيب', 'Merchandising steps', true, ['items' => self::opts([
                    'clean' => ['تنظيف الرف', 'Clean the shelf'], 'face' => ['إبراز الواجهات', 'Face up products'], 'fifo' => ['تدوير الأقدم أولاً', 'Rotate oldest first'], 'tags' => ['تثبيت بطاقات السعر', 'Fix price tags'],
                ])]),
                self::f('facings', 'number', 'عدد الواجهات', 'Number of facings', true, ['min' => 0, 'max' => 500]),
                self::f('stock_level', 'single_choice', 'مستوى المخزون على الرف', 'Shelf stock level', true, ['options' => $level]),
            ], [['key' => 'shelf_empty', 'field' => 'stock_level', 'op' => 'eq', 'value' => 'empty', 'severity' => 'high', 'message' => ['ar' => 'الرف فارغ', 'en' => 'Shelf is empty']]]],
            ['inventory_audit', 'جرد المخزون', 'Inventory audit', 'inventory_audit', [
                self::f('counted_units', 'number', 'عدد الوحدات المجرودة', 'Units counted', true, ['min' => 0, 'max' => 100000]),
                self::f('damaged_units', 'number', 'وحدات تالفة', 'Damaged units', true, ['min' => 0, 'max' => 100000]),
                $yes('backroom_checked', 'هل تم فحص المخزن الخلفي؟', 'Back room checked?'),
            ], []],
            ['price_monitoring', 'رصد الأسعار', 'Price monitoring', 'price_check', [
                self::f('shelf_price', 'currency', 'سعر الرف (د.ع)', 'Shelf price (IQD)', true, ['min' => 0]),
                $yes('price_tag_present', 'هل بطاقة السعر موجودة؟', 'Price tag present?'),
                self::photo('price_tag_photo', 'صورة بطاقة السعر', 'Price tag photo', 'other'),
            ], [['key' => 'price_low', 'field' => 'shelf_price', 'op' => 'lt', 'value' => 250, 'severity' => 'medium', 'message' => ['ar' => 'سعر منخفض بشكل غير معتاد', 'en' => 'Unusually low price']]]],
            ['expiry_audit', 'فحص الصلاحية', 'Expiry audit', 'expiry_audit', [
                self::f('nearest_expiry', 'date', 'أقرب تاريخ انتهاء', 'Nearest expiry date'),
                self::f('expired_units', 'number', 'وحدات منتهية الصلاحية', 'Expired units', true, ['min' => 0, 'max' => 100000]),
                $yes('expired_removed', 'هل أُزيلت المنتجات المنتهية؟', 'Expired items removed?'),
            ], [['key' => 'expired_found', 'field' => 'expired_units', 'op' => 'gt', 'value' => 0, 'severity' => 'high', 'message' => ['ar' => 'وُجدت منتجات منتهية', 'en' => 'Expired products found']]]],
            ['competitor_analysis', 'تحليل المنافسين', 'Competitor analysis', 'market_survey', [
                self::f('competitor_brand', 'text', 'العلامة المنافسة', 'Competitor brand', true, ['max_length' => 120]),
                self::f('competitor_price', 'currency', 'سعر المنافس (د.ع)', 'Competitor price (IQD)', true, ['min' => 0]),
                $yes('competitor_promo', 'هل لدى المنافس عرض ترويجي؟', 'Competitor running a promotion?'),
                self::f('promo_details', 'text', 'تفاصيل العرض', 'Promotion details', true, ['max_length' => 500, 'show_if' => ['field' => 'competitor_promo', 'equals' => true]]),
            ], []],
            ['planogram_audit', 'مطابقة مخطط الرف', 'Planogram audit', 'planogram', [
                $yes('planogram_match', 'هل يطابق الرف المخطط؟', 'Shelf matches planogram?'),
                self::f('deviations', 'text', 'الاختلافات', 'Deviations', true, ['max_length' => 1000, 'show_if' => ['field' => 'planogram_match', 'equals' => false]]),
                self::f('compliance_score', 'rating', 'درجة الالتزام (1-5)', 'Compliance score (1-5)'),
            ], []],
            ['product_availability', 'توفر المنتجات', 'Product availability', 'inventory_audit', [
                $yes('product_available', 'هل المنتج متوفر على الرف؟', 'Product on shelf?'),
                self::f('stock_level', 'single_choice', 'مستوى المخزون', 'Stock level', true, ['options' => $level, 'show_if' => ['field' => 'product_available', 'equals' => true]]),
                self::f('barcode', 'barcode', 'الباركود', 'Barcode', false, ['max_length' => 40]),
            ], [['key' => 'out_of_stock', 'field' => 'product_available', 'op' => 'eq', 'value' => false, 'severity' => 'high', 'message' => ['ar' => 'المنتج غير متوفر', 'en' => 'Out of stock']]]],
            ['promotion_campaign', 'حملة ترويجية', 'Promotion campaign', 'promotion', [
                self::f('customers_engaged', 'number', 'عدد الزبائن الذين تم التحدث معهم', 'Customers engaged', true, ['min' => 0, 'max' => 10000]),
                self::f('units_sold', 'number', 'الوحدات المباعة', 'Units sold', false, ['min' => 0, 'max' => 100000]),
                $yes('materials_displayed', 'هل عُرضت مواد الحملة؟', 'Campaign materials displayed?'),
            ], []],
            ['mystery_shopper', 'المتسوق الخفي', 'Mystery shopper', 'mystery_shopping', [
                self::f('greeting', 'rating', 'الترحيب (1-5)', 'Greeting (1-5)'),
                self::f('product_knowledge', 'rating', 'معرفة الموظف بالمنتج (1-5)', 'Staff product knowledge (1-5)'),
                $yes('recommended_brand', 'هل أوصى الموظف بالعلامة؟', 'Staff recommended the brand?'),
                self::f('visit_time', 'time', 'وقت الزيارة', 'Visit time'),
            ], []],
            ['market_survey', 'استبيان السوق', 'Market survey', 'market_survey', [
                self::f('store_traffic', 'single_choice', 'حركة الزبائن', 'Store traffic', true, ['options' => self::opts(['low' => ['قليلة', 'Low'], 'medium' => ['متوسطة', 'Medium'], 'high' => ['عالية', 'High']])]),
                self::f('categories_present', 'multiple_choice', 'الفئات المتوفرة', 'Categories present', true, ['options' => self::opts(['beverages' => ['مشروبات', 'Beverages'], 'snacks' => ['وجبات خفيفة', 'Snacks'], 'dairy' => ['ألبان', 'Dairy'], 'care' => ['عناية شخصية', 'Personal care']])]),
                self::f('owner_feedback', 'text', 'ملاحظات صاحب المتجر', 'Owner feedback', false, ['max_length' => 1000]),
            ], []],
            ['posm_audit', 'فحص مواد العرض', 'POSM audit', 'posm_installation', [
                $yes('posm_installed', 'هل مواد العرض مثبتة؟', 'POSM installed?'),
                self::f('posm_condition', 'single_choice', 'حالة المواد', 'Condition', true, ['options' => self::opts(['good' => ['جيدة', 'Good'], 'damaged' => ['تالفة', 'Damaged'], 'missing' => ['مفقودة', 'Missing']]), 'show_if' => ['field' => 'posm_installed', 'equals' => true]]),
                self::photo('posm_photo', 'صورة مواد العرض', 'POSM photo', 'other'),
            ], [['key' => 'posm_damaged', 'field' => 'posm_condition', 'op' => 'in', 'value' => ['damaged', 'missing'], 'severity' => 'medium', 'message' => ['ar' => 'مواد العرض تالفة أو مفقودة', 'en' => 'POSM damaged or missing']]]],
            ['new_product_launch', 'إطلاق منتج جديد', 'New product launch', 'promotion', [
                $yes('listed', 'هل المنتج الجديد مدرج في المتجر؟', 'New product listed in store?'),
                self::f('launch_price', 'currency', 'سعر الإطلاق (د.ع)', 'Launch price (IQD)', true, ['min' => 0, 'show_if' => ['field' => 'listed', 'equals' => true]]),
                self::f('shelf_position', 'single_choice', 'موقع الرف', 'Shelf position', true, ['options' => self::opts(['eye' => ['مستوى العين', 'Eye level'], 'top' => ['أعلى', 'Top'], 'bottom' => ['أسفل', 'Bottom']]), 'show_if' => ['field' => 'listed', 'equals' => true]]),
            ], []],
        ];
    }
}
