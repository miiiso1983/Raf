<?php

namespace App\Modules\RetailNetwork\Support;

/**
 * Store-name normalization for duplicate detection (REQ-RTL-005).
 * Arabic: strip diacritics & tatweel, unify alef/ya/ta-marbuta/hamza forms, drop generic store words.
 * English: lowercase, drop punctuation and generic words.
 */
final class NameNormalizer
{
    private const GENERIC_AR = ['سوبر ماركت', 'سوبرماركت', 'هايبر ماركت', 'هايبرماركت', 'هايبر', 'ماركت', 'اسواق', 'سوق', 'مول', 'محلات', 'محل', 'شركه', 'مركز', 'فرع'];

    private const GENERIC_EN = ['super market', 'supermarket', 'hyper market', 'hypermarket', 'hyper', 'market', 'markets', 'mall', 'store', 'stores', 'shop', 'branch', 'co', 'company', 'the'];

    public static function normalize(string $name): string
    {
        $s = mb_strtolower(trim($name));
        $s = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $s);          // harakat, superscript alef, tatweel
        $s = strtr($s, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي', 'ء' => '',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $s = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $s);
        $s = ' '.preg_replace('/\s+/u', ' ', $s).' ';
        foreach (array_merge(self::normalizedGenericAr(), self::GENERIC_EN) as $w) {
            $s = str_replace(' '.$w.' ', ' ', $s);
        }
        $s = preg_replace('/(^| )ال(?=\p{L}{3,})/u', '$1', $s); // drop definite article on longer words
        $s = trim(preg_replace('/\s+/u', ' ', $s));

        return $s === '' ? mb_strtolower(trim($name)) : $s;
    }

    /** Similarity 0..1 on normalized names (character-level, multibyte-safe). */
    public static function similarity(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }
        // Token containment: "رحمه" vs "رحمه جديده" are likely the same business (branch/extra word).
        $ta = array_filter(explode(' ', $a));
        $tb = array_filter(explode(' ', $b));
        $containment = 0.0;
        if ($ta && $tb) {
            $short = count($ta) <= count($tb) ? $ta : $tb;
            $long = count($ta) <= count($tb) ? $tb : $ta;
            if (! array_diff($short, $long)) {
                $containment = 0.85;
            }
        }
        $a1 = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY);
        $b1 = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY);
        $n = count($a1);
        $m = count($b1);
        if ($n === 0 || $m === 0) {
            return 0.0;
        }
        $prev = range(0, $m);
        for ($i = 1; $i <= $n; $i++) {
            $cur = [$i];
            for ($j = 1; $j <= $m; $j++) {
                $cur[$j] = min($prev[$j] + 1, $cur[$j - 1] + 1, $prev[$j - 1] + ($a1[$i - 1] === $b1[$j - 1] ? 0 : 1));
            }
            $prev = $cur;
        }

        return max($containment, 1 - $prev[$m] / max($n, $m));
    }

    private static function normalizedGenericAr(): array
    {
        static $cache;

        return $cache ??= array_map(fn ($w) => strtr($w, ['أ' => 'ا', 'ة' => 'ه']), self::GENERIC_AR);
    }
}
