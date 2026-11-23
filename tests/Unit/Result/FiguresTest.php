<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Result;

use Iq\Result\Figures;
use PHPUnit\Framework\TestCase;

final class FiguresTest extends TestCase
{
    /** @return list<array{name: string, years: string, field: string, iq: int}> */
    private function all(): array
    {
        return Figures::nearest(100, 1000);
    }

    public function testHasAboutFortyFiveFigures(): void
    {
        self::assertGreaterThanOrEqual(40, count($this->all()));
    }

    public function testNamesAreUnique(): void
    {
        $names = array_column($this->all(), 'name');
        self::assertSame(array_values(array_unique($names)), $names);
    }

    public function testYearsUseEnDashFormat(): void
    {
        foreach ($this->all() as $figure) {
            self::assertMatchesRegularExpression('/^\d{3,4}–\d{3,4}$/u', $figure['years'], $figure['name']);
        }
    }

    public function testIqIsWithinPlausibleRange(): void
    {
        foreach ($this->all() as $figure) {
            self::assertGreaterThanOrEqual(80, $figure['iq'], $figure['name']);
            self::assertLessThanOrEqual(200, $figure['iq'], $figure['name']);
        }
    }

    public function testFieldIsNonEmpty(): void
    {
        foreach ($this->all() as $figure) {
            self::assertNotSame('', trim($figure['field']), $figure['name']);
        }
    }

    public function testEntriesHaveExactlyTheDocumentedKeys(): void
    {
        foreach ($this->all() as $figure) {
            self::assertSame(['name', 'years', 'field', 'iq'], array_keys($figure));
        }
    }

    public function testNearestReturnsRequestedCount(): void
    {
        self::assertCount(3, Figures::nearest(120));
        self::assertCount(1, Figures::nearest(120, 1));
        self::assertCount(5, Figures::nearest(120, 5));
    }

    public function testNearestReturnsAllWhenNIsLargerThanData(): void
    {
        self::assertCount(count($this->all()), Figures::nearest(120, 10000));
    }

    public function testNearestWithZeroOrNegativeNReturnsEmpty(): void
    {
        self::assertSame([], Figures::nearest(120, 0));
        self::assertSame([], Figures::nearest(120, -2));
    }

    public function testResultIsSortedByIqAscending(): void
    {
        $result = Figures::nearest(131, 8);
        $iqs = array_column($result, 'iq');
        $sorted = $iqs;
        sort($sorted);
        self::assertSame($sorted, $iqs);
    }

    public function testNearestPicksClosestByDistance(): void
    {
        // Элвис Пресли (90) отстоит от 93 на 3, ближайший из следующих (IQ 100) — на 7.
        $result = Figures::nearest(93, 1);
        self::assertSame('Элвис Пресли', $result[0]['name']);
    }

    public function testTieBreaksByLowerIqFirst(): void
    {
        // 95 находится ровно посередине между 90 и 100: при равном расстоянии выигрывает меньший IQ.
        $result = Figures::nearest(95, 1);
        self::assertSame(90, $result[0]['iq']);
        self::assertSame('Элвис Пресли', $result[0]['name']);
    }

    public function testTieBreaksByNameWhenIqIsEqual(): void
    {
        // Два человека с IQ 100 на одинаковом расстоянии: порядок по имени.
        $result = Figures::nearest(100, 2);
        self::assertSame([100, 100], array_column($result, 'iq'));
        $names = array_column($result, 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $names);
    }

    public function testExtremeLowIqReturnsLowestFigures(): void
    {
        $result = Figures::nearest(40, 3);
        self::assertCount(3, $result);
        self::assertSame(90, $result[0]['iq']);
        self::assertSame([90, 100, 100], array_column($result, 'iq'));
    }

    public function testExtremeHighIqReturnsHighestFigures(): void
    {
        $result = Figures::nearest(200, 3);
        self::assertSame(['Роберт Фишер', 'Исаак Ньютон', 'Блез Паскаль'], array_column($result, 'name'));
        self::assertSame([187, 190, 195], array_column($result, 'iq'));
    }

    public function testEveryIqFromEightyFiveToOneSixtyHasCloseFigure(): void
    {
        for ($iq = 85; $iq <= 160; $iq++) {
            $closest = Figures::nearest($iq, 1)[0];
            self::assertLessThanOrEqual(
                8,
                abs($closest['iq'] - $iq),
                sprintf('для IQ %d ближайший — %s (%d)', $iq, $closest['name'], $closest['iq']),
            );
        }
    }
}
