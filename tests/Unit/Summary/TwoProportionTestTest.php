<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Summary;

use Iq\Summary\TwoProportionTest;
use PHPUnit\Framework\TestCase;

/** z-тест двух долей: p-value сверен с таблицей нормального распределения, вердикт — с порогами выборки. */
final class TwoProportionTestTest extends TestCase
{
    public function testPValueMatchesTheTextbookExample(): void
    {
        // 100/1000 против 130/1000: pooled = 0,115, z = −2,1026, p = 0,0355.
        self::assertEqualsWithDelta(0.0355, TwoProportionTest::pValue(100, 1000, 130, 1000), 0.0001);
        // Симметрично по порядку вариантов.
        self::assertEqualsWithDelta(0.0355, TwoProportionTest::pValue(130, 1000, 100, 1000), 0.0001);
    }

    public function testPValueIsOneForEqualRatesAndNearFiveAtOnePointNineSix(): void
    {
        self::assertEqualsWithDelta(1.0, TwoProportionTest::pValue(50, 500, 100, 1000), 1e-6);
        // 0,5 против 0,5 + 1,96·se при n = 10000, pooled ≈ 0,5: se = sqrt(0,25·2/10000) = 0,007071 → разница 0,013859.
        self::assertEqualsWithDelta(0.05, TwoProportionTest::pValue(5000, 10000, 5000 + 139, 10000), 0.001);
    }

    public function testUndefinedWhenThereIsNothingToCompare(): void
    {
        self::assertNull(TwoProportionTest::pValue(0, 0, 5, 10));
        self::assertNull(TwoProportionTest::pValue(0, 100, 0, 100), 'доля 0 в обоих вариантах');
        self::assertNull(TwoProportionTest::pValue(100, 100, 50, 50), 'доля 100 % в обоих');
    }

    public function testVerdictNeedsEnoughVisitorsAndEvents(): void
    {
        self::assertSame('low_data', TwoProportionTest::verdict(30, 99, 10, 1000)['code']);
        self::assertSame('low_data', TwoProportionTest::verdict(30, 1000, 10, 99)['code']);
        self::assertStringContainsString('100 посетителей', TwoProportionTest::verdict(30, 99, 10, 1000)['text']);
        self::assertSame('low_data', TwoProportionTest::verdict(5, 1000, 4, 1000)['code'], 'событий слишком мало');
    }

    public function testVerdictSaysBetterWorseOrNoDifferenceInPlainRussian(): void
    {
        $better = TwoProportionTest::verdict(130, 1000, 100, 1000);
        self::assertSame('better', $better['code']);
        self::assertStringStartsWith('Лучше контроля (p = 0.035)', $better['text']);
        self::assertStringContainsString('не останавливайте тест', $better['text']);

        $worse = TwoProportionTest::verdict(100, 1000, 130, 1000);
        self::assertSame('worse', $worse['code']);
        self::assertStringStartsWith('Хуже контроля', $worse['text']);

        $same = TwoProportionTest::verdict(110, 1000, 100, 1000);
        self::assertSame('no_difference', $same['code']);
        self::assertStringStartsWith('Различия не видно', $same['text']);
    }
}
