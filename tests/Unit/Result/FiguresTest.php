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
        return Figures::all();
    }

    public function testHasAboutFortyFiveFigures(): void
    {
        self::assertGreaterThanOrEqual(35, count($this->all()));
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
        $near = array_filter($this->all(), static fn (array $p): bool => abs($p['iq'] - 120) <= Figures::MAX_DISTANCE);
        self::assertCount(count($near), Figures::nearest(120, 10000));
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
        // Фишер (187) отстоит от 188 на 1, Ньютон (190) — на 2.
        self::assertSame('Роберт Фишер', Figures::nearest(188, 1)[0]['name']);
    }

    public function testTieBreaksByLowerIqFirst(): void
    {
        // 186 — ровно между Гёте (185) и Фишером (187): при равном расстоянии выигрывает меньший IQ.
        self::assertSame('Иоганн Вольфганг Гёте', Figures::nearest(186, 1)[0]['name']);
    }

    public function testTieBreaksByNameWhenIqIsEqual(): void
    {
        // Несколько человек с IQ 120 на одинаковом расстоянии: порядок по имени.
        $result = Figures::nearest(120, 2);
        self::assertSame([120, 120], array_column($result, 'iq'));
        $names = array_column($result, 'name');
        $sorted = $names;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $names);
    }

    public function testNobodyIsShownWhenNoEstimateIsWithinFifteenPoints(): void
    {
        self::assertSame([], Figures::nearest(40, 3));
        self::assertSame([], Figures::nearest(104, 3));
        foreach (Figures::nearest(110, 10) as $p) {
            self::assertLessThanOrEqual(Figures::MAX_DISTANCE, abs($p['iq'] - 110));
        }
    }

    public function testExtremeHighIqReturnsHighestFigures(): void
    {
        $result = Figures::nearest(200, 3);
        self::assertSame(['Роберт Фишер', 'Исаак Ньютон', 'Блез Паскаль'], array_column($result, 'name'));
        self::assertSame([187, 190, 195], array_column($result, 'iq'));
    }

    public function testEveryIqFromOneTwelveToOneSixtyHasCloseFigure(): void
    {
        for ($iq = 112; $iq <= 160; $iq++) {
            $closest = Figures::nearest($iq, 1)[0];
            self::assertLessThanOrEqual(
                8,
                abs($closest['iq'] - $iq),
                sprintf('для IQ %d ближайший — %s (%d)', $iq, $closest['name'], $closest['iq']),
            );
        }
    }
}
