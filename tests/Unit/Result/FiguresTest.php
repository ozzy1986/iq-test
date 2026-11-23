<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Result;

use Iq\Result\Figures;
use PHPUnit\Framework\TestCase;

final class FiguresTest extends TestCase
{
    /** @return list<array{name: string, years: string, field: string, iq: int, portrait: string|null}> */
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
            self::assertSame(['name', 'years', 'field', 'iq', 'portrait'], array_keys($figure));
        }
    }

    public function testPickReturnsRequestedCount(): void
    {
        self::assertCount(3, Figures::pick(120, 'a'));
        self::assertCount(1, Figures::pick(120, 'a', 1));
        self::assertCount(5, Figures::pick(120, 'a', 5));
    }

    public function testPickReturnsAllEligibleWhenNIsLargerThanData(): void
    {
        $near = array_filter($this->all(), static fn (array $p): bool => abs($p['iq'] - 120) <= Figures::MAX_DISTANCE);
        self::assertCount(count($near), Figures::pick(120, 'a', 10000));
    }

    public function testPickWithZeroOrNegativeNReturnsEmpty(): void
    {
        self::assertSame([], Figures::pick(120, 'a', 0));
        self::assertSame([], Figures::pick(120, 'a', -2));
    }

    public function testPickIsDeterministicForTheSameSeed(): void
    {
        self::assertSame(Figures::pick(130, 'session-1'), Figures::pick(130, 'session-1'));
    }

    public function testDifferentSeedsGiveDifferentSelections(): void
    {
        $sets = [];
        for ($i = 0; $i < 40; $i++) {
            $sets[implode('|', array_column(Figures::pick(130, "seed-$i"), 'name'))] = true;
        }
        self::assertGreaterThan(10, count($sets));
    }

    public function testResultIsSortedByIqAscending(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $iqs = array_column(Figures::pick(131, "s$i", 8), 'iq');
            $sorted = $iqs;
            sort($sorted);
            self::assertSame($sorted, $iqs);
        }
    }

    public function testNobodyIsShownWhenNoEstimateIsWithinFifteenPoints(): void
    {
        self::assertSame([], Figures::pick(40, 'a'));
        self::assertSame([], Figures::pick(104, 'a'));
    }

    public function testAllPicksAreWithinFifteenPoints(): void
    {
        for ($iq = 105; $iq <= 210; $iq += 3) {
            for ($i = 0; $i < 10; $i++) {
                foreach (Figures::pick($iq, "s$i") as $p) {
                    self::assertLessThanOrEqual(Figures::MAX_DISTANCE, abs($p['iq'] - $iq));
                }
            }
        }
    }

    public function testEveryIqFromOneTwelveToOneSixtyHasThreeCandidates(): void
    {
        for ($iq = 112; $iq <= 160; $iq++) {
            self::assertCount(3, Figures::pick($iq, 'a'), "IQ $iq");
        }
    }

    public function testPortraitFieldMatchesTheFilesInTheBuild(): void
    {
        $dir = dirname(__DIR__, 3) . '/web/public/figures';
        foreach (Figures::PORTRAITS as $slug) {
            self::assertContains($slug, Figures::slugs());
            self::assertFileExists("$dir/$slug.webp");
        }
        foreach ($this->all() as $figure) {
            self::assertTrue($figure['portrait'] === null || str_starts_with($figure['portrait'], '/figures/'));
        }
        self::assertSame(count(Figures::PORTRAITS), count(array_filter($this->all(), static fn (array $f): bool => $f['portrait'] !== null)));
    }

    public function testSlugsAreUniqueAscii(): void
    {
        $slugs = Figures::slugs();
        self::assertSame(array_values(array_unique($slugs)), $slugs);
        foreach ($slugs as $slug) {
            self::assertMatchesRegularExpression('/^[a-z0-9]+$/', $slug);
        }
    }
}
