<?php

namespace Tests\Unit;

use App\Modules\RetailNetwork\Support\NameNormalizer as N;
use PHPUnit\Framework\TestCase;

/** Scenarios: REQ-RTL-005 AT-05 */
class NameNormalizerTest extends TestCase
{
    public function test_arabic_variants_normalize_equal(): void
    {
        $this->assertSame(N::normalize('أسواق الرَّحمة'), N::normalize('اسواق الرحمه'));
        $this->assertSame(N::normalize('سوبر ماركت الهدى'), N::normalize('الهدى سوبرماركت'));
        $this->assertSame(N::normalize('هايبر  ماركت  النخيل'), N::normalize('النخيل'));
        $this->assertSame(N::normalize('مـــول الزيتون'), N::normalize('الزيتون'));
        $this->assertSame('1', N::normalize('فرع ١'));
    }

    public function test_english_variants(): void
    {
        $this->assertSame(N::normalize('Al-Huda Supermarket'), N::normalize('al huda super market'));
    }

    public function test_similarity(): void
    {
        $this->assertSame(1.0, N::similarity('هدى', 'هدى'));
        $this->assertGreaterThan(0.75, N::similarity(N::normalize('اسواق الحمراء'), N::normalize('أسواق الحمرا')));
        $this->assertLessThan(0.5, N::similarity(N::normalize('النخيل'), N::normalize('الزيتون')));
    }
}
