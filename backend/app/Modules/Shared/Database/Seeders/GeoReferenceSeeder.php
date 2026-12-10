<?php

namespace App\Modules\Shared\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Iraq's 18 governorates (+ Halabja) and Baghdad districts for the launch city. */
class GeoReferenceSeeder extends Seeder
{
    public const GOVERNORATES = [
        ['BGD', 'بغداد', 'Baghdad', false], ['BSR', 'البصرة', 'Basra', false], ['NIN', 'نينوى', 'Nineveh', false],
        ['ERB', 'أربيل', 'Erbil', true], ['SUL', 'السليمانية', 'Sulaymaniyah', true], ['DUH', 'دهوك', 'Duhok', true],
        ['HAL', 'حلبجة', 'Halabja', true], ['KRK', 'كركوك', 'Kirkuk', false], ['ANB', 'الأنبار', 'Anbar', false],
        ['BBL', 'بابل', 'Babil', false], ['KRB', 'كربلاء', 'Karbala', false], ['NJF', 'النجف', 'Najaf', false],
        ['QAD', 'القادسية', 'Al-Qadisiyah', false], ['MUT', 'المثنى', 'Muthanna', false], ['DQR', 'ذي قار', 'Dhi Qar', false],
        ['MYS', 'ميسان', 'Maysan', false], ['WST', 'واسط', 'Wasit', false], ['SLD', 'صلاح الدين', 'Salah al-Din', false],
        ['DIY', 'ديالى', 'Diyala', false],
    ];

    public const BAGHDAD_DISTRICTS = [
        ['BGD-KRK', 'الكرخ', 'Karkh'], ['BGD-RSF', 'الرصافة', 'Rusafa'], ['BGD-ADH', 'الأعظمية', 'Adhamiyah'],
        ['BGD-KDH', 'الكاظمية', 'Kadhimiya'], ['BGD-MNS', 'المنصور', 'Mansour'], ['BGD-SDR', 'مدينة الصدر', 'Sadr City'],
        ['BGD-NAH', 'بغداد الجديدة', 'New Baghdad'], ['BGD-KRD', 'الكرادة', 'Karrada'], ['BGD-DOR', 'الدورة', 'Dora'],
        ['BGD-ABG', 'أبو غريب', 'Abu Ghraib'], ['BGD-MHM', 'المحمودية', 'Mahmudiya'], ['BGD-TJI', 'الطارمية', 'Tarmiyah'],
        ['BGD-ZYN', 'زيونة', 'Zayouna'], ['BGD-JDR', 'الجادرية', 'Jadriya'], ['BGD-YRM', 'اليرموك', 'Yarmouk'],
    ];

    public function run(): void
    {
        foreach (self::GOVERNORATES as [$code, $ar, $en, $kri]) {
            DB::table('governorates')->insertOrIgnore(['code' => $code, 'name' => json_encode(['ar' => $ar, 'en' => $en], JSON_UNESCAPED_UNICODE), 'is_kri' => $kri]);
        }
        $bgd = DB::table('governorates')->where('code', 'BGD')->value('id');
        foreach (self::BAGHDAD_DISTRICTS as [$code, $ar, $en]) {
            DB::table('districts')->insertOrIgnore(['governorate_id' => $bgd, 'code' => $code, 'name' => json_encode(['ar' => $ar, 'en' => $en], JSON_UNESCAPED_UNICODE)]);
        }
    }
}
