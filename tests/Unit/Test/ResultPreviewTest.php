<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Test;

use Iq\Scoring\Scorer;
use Iq\Test\ResultPreview;
use Iq\Test\SessionStatus;
use Iq\Test\TestSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ResultPreviewTest extends TestCase
{
    /** Полный набор ключей превью: новый ключ — осознанное решение, а не случайная утечка. */
    private const KEYS = ['answered', 'categories', 'duration_sec', 'iq', 'level', 'margin', 'percentile', 'teaser', 'total'];

    private const TITLES = ['Визуальные паттерны', 'Числовые закономерности', 'Логические выводы', 'Вербальная логика'];

    /**
     * @param array<string, array{correct: int, total: int}> $breakdown
     */
    private static function finished(array $breakdown, int $iq = 112): TestSession
    {
        $utc = new \DateTimeZone('UTC');
        return new TestSession(
            id: 'sid',
            profileId: 'pid',
            createdAt: new \DateTimeImmutable('2026-11-22 18:00:00.500', $utc),
            status: SessionStatus::Finished,
            questions: [],
            answers: ['q1' => 0, 'q2' => 1],
            finishedAt: new \DateTimeImmutable('2026-11-22 18:07:30.250', $utc),
            correct: 17,
            iq: $iq,
            iqMargin: 6,
            percentile: 79,
            breakdown: $breakdown,
        );
    }

    public function testHasExactlyTheFreeKeysAndStoredScore(): void
    {
        $preview = ResultPreview::of(self::finished([
            'pattern' => ['correct' => 6, 'total' => 12],
            'num' => ['correct' => 7, 'total' => 8],
            'logic' => ['correct' => 2, 'total' => 5],
            'verbal' => ['correct' => 2, 'total' => 5],
        ]));

        $keys = array_keys($preview);
        sort($keys);
        self::assertSame(self::KEYS, $keys);
        self::assertSame(449, $preview['duration_sec']);
        self::assertSame(2, $preview['answered']);
        self::assertSame(0, $preview['total']);
        self::assertSame(self::TITLES, $preview['categories']);
        self::assertSame(112, $preview['iq']);
        self::assertSame(6, $preview['margin']);
        self::assertSame(79, $preview['percentile']);
        self::assertSame(Scorer::levelFor(112), $preview['level']);
        self::assertSame(['key' => 'num', 'title' => 'Числовые закономерности', 'correct' => 7, 'total' => 8], $preview['teaser']);
    }

    /** @return iterable<string, array{array<string, array{correct: int, total: int}>, string}> */
    public static function teasers(): iterable
    {
        yield 'всё на нуле — первая по порядку' => [[
            'pattern' => ['correct' => 0, 'total' => 12], 'num' => ['correct' => 0, 'total' => 8],
            'logic' => ['correct' => 0, 'total' => 5], 'verbal' => ['correct' => 0, 'total' => 5],
        ], 'pattern'];
        yield 'равные доли — раньше по порядку' => [[
            'pattern' => ['correct' => 6, 'total' => 12], 'num' => ['correct' => 4, 'total' => 8],
            'logic' => ['correct' => 5, 'total' => 5], 'verbal' => ['correct' => 5, 'total' => 5],
        ], 'logic'];
        yield 'доля, а не число верных' => [[
            'pattern' => ['correct' => 9, 'total' => 12], 'num' => ['correct' => 6, 'total' => 8],
            'logic' => ['correct' => 3, 'total' => 5], 'verbal' => ['correct' => 4, 'total' => 5],
        ], 'verbal'];
        yield 'порядок ключей в базе не важен' => [[
            'verbal' => ['correct' => 4, 'total' => 5], 'logic' => ['correct' => 4, 'total' => 5],
            'num' => ['correct' => 1, 'total' => 8], 'pattern' => ['correct' => 1, 'total' => 12],
        ], 'logic'];
    }

    /** @param array<string, array{correct: int, total: int}> $breakdown */
    #[DataProvider('teasers')]
    public function testTeaserIsTheStrongestCategoryWithTieBreakByOrder(array $breakdown, string $key): void
    {
        $teaser = ResultPreview::of(self::finished($breakdown))['teaser'];
        self::assertSame($key, $teaser['key']);
        self::assertSame($breakdown[$key]['correct'], $teaser['correct']);
        self::assertSame($breakdown[$key]['total'], $teaser['total']);
    }

    public function testLevelFollowsStoredIq(): void
    {
        $breakdown = ['pattern' => ['correct' => 1, 'total' => 12], 'num' => ['correct' => 1, 'total' => 8],
            'logic' => ['correct' => 1, 'total' => 5], 'verbal' => ['correct' => 1, 'total' => 5]];
        self::assertSame('Очень высокий', ResultPreview::of(self::finished($breakdown, 135))['level']['title']);
        self::assertSame('Ниже среднего', ResultPreview::of(self::finished($breakdown, 70))['level']['title']);
    }

    public function testRefusesUnfinishedOrUnscoredSession(): void
    {
        $started = new TestSession('sid', 'pid', new \DateTimeImmutable(), SessionStatus::Started, [], []);
        try {
            ResultPreview::of($started);
            self::fail('у начатого теста превью нет');
        } catch (\LogicException) {
        }
        $this->expectException(\LogicException::class);
        ResultPreview::of(self::finished([]));
    }
}
