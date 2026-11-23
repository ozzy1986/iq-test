<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Summary;

use Iq\Container;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Summary\MoscowDay;
use Iq\Summary\Rollup;
use Iq\Summary\Row;
use Iq\Tests\FrozenClock;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/** Сводки по cron (4.6): каждое число выводится вручную из SummaryFixture. */
final class RollupTest extends TestCase
{
    private Container $app;
    private Database $db;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->instance(Clock::class, new FrozenClock(SummaryFixture::NOW));
        $this->db = $this->app->get(Database::class);
        (new SummaryFixture($this->db))->standard();
    }

    /** @return array<string, array<string, mixed>> ячейка «источник|эксперимент|вариант» ⇒ строка */
    private function funnel(string $day = SummaryFixture::DAY): array
    {
        $out = [];
        foreach ($this->db->all('SELECT * FROM daily_funnel WHERE day = ?', [$day]) as $r) {
            $out[Row::str($r, 'source') . '|' . Row::str($r, 'variant_key') . '|' . Row::str($r, 'variant')] = $r;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, int>
     */
    private static function steps(array $row): array
    {
        $out = [];
        foreach (['visitors', 'visits', 'landing', 'quiz_start', 'q5', 'q15', 'q30_answered', 'quiz_finish', 'paywall_view', 'checkout_view', 'paid', 'revenue_kopecks'] as $k) {
            $v = $row[$k];
            self::assertIsInt($v);
            $out[$k] = $v;
        }
        return $out;
    }

    private function rollup(int $days = 1): void
    {
        self::assertNotNull($this->app->get(Rollup::class)->run($days));
    }

    public function testMoscowDayBoundariesAreUtcPlusThree(): void
    {
        $day = MoscowDay::of('2026-11-22');
        self::assertSame('2026-11-21 21:00:00.000', $day->startUtc());
        self::assertSame('2026-11-22 21:00:00.000', $day->endUtc());
        self::assertSame('2026-11-22', MoscowDay::containing(new \DateTimeImmutable('2026-11-22 20:59:59 UTC'))->date);
        self::assertSame('2026-11-23', MoscowDay::containing(new \DateTimeImmutable('2026-11-22 21:00:00 UTC'))->date);
        self::assertSame('2026-11-21', $day->plusDays(-1)->date);
        self::assertSame(3, $day->daysTo(MoscowDay::of('2026-11-25')));
        $this->expectException(\InvalidArgumentException::class);
        MoscowDay::of('2026-02-30');
    }

    public function testFunnelBySourceMatchesTheHandCountedFixture(): void
    {
        $this->rollup();
        $rows = $this->funnel();
        $plain = array_values(array_filter(array_keys($rows), static fn (string $k): bool => str_ends_with($k, '||')));
        sort($plain);
        self::assertSame(['direct||', 't.me||', 'tg||', 'unknown||'], $plain);

        // tg: V1, V2 (визиты сегодня) + V5 (источник — по вчерашнему визиту). 'TG ' нормализуется в 'tg'.
        self::assertSame(
            ['visitors' => 2, 'visits' => 2, 'landing' => 2, 'quiz_start' => 3, 'q5' => 3, 'q15' => 2, 'q30_answered' => 2, 'quiz_finish' => 2, 'paywall_view' => 1, 'checkout_view' => 1, 'paid' => 2, 'revenue_kopecks' => 5800],
            self::steps($rows['tg||']),
        );
        // t.me: V3, два визита, только лендинг. Реферер приводится к нижнему регистру.
        self::assertSame(
            ['visitors' => 1, 'visits' => 2, 'landing' => 1, 'quiz_start' => 0, 'q5' => 0, 'q15' => 0, 'q30_answered' => 0, 'quiz_finish' => 0, 'paywall_view' => 0, 'checkout_view' => 0, 'paid' => 0, 'revenue_kopecks' => 0],
            self::steps($rows['t.me||']),
        );
        // direct: V4 (лендинг, 3 ответа — не дошёл до 5) и V6 (визит в первую секунду дня); V7 — уже завтра.
        self::assertSame(
            ['visitors' => 2, 'visits' => 2, 'landing' => 1, 'quiz_start' => 1, 'q5' => 0, 'q15' => 0, 'q30_answered' => 0, 'quiz_finish' => 0, 'paywall_view' => 0, 'checkout_view' => 0, 'paid' => 0, 'revenue_kopecks' => 0],
            self::steps($rows['direct||']),
        );
        // unknown: прохождение без cookie посетителя; деньги не теряются, посетителей нет.
        self::assertSame(
            ['visitors' => 0, 'visits' => 0, 'landing' => 0, 'quiz_start' => 1, 'q5' => 1, 'q15' => 0, 'q30_answered' => 0, 'quiz_finish' => 0, 'paywall_view' => 0, 'checkout_view' => 0, 'paid' => 1, 'revenue_kopecks' => 39900],
            self::steps($rows['unknown||']),
        );
    }

    public function testFunnelSlicesByExperimentVariant(): void
    {
        $this->rollup();
        $rows = $this->funnel();
        self::assertCount(8, $rows, '4 источника без среза + 2 + 2 среза по smoke');
        self::assertSame(
            ['visitors' => 1, 'visits' => 1, 'landing' => 1, 'quiz_start' => 2, 'q5' => 2, 'q15' => 2, 'q30_answered' => 2, 'quiz_finish' => 2, 'paywall_view' => 1, 'checkout_view' => 1, 'paid' => 2, 'revenue_kopecks' => 5800],
            self::steps($rows['tg|smoke|a']),
        );
        self::assertSame(['visitors' => 1, 'visits' => 2, 'landing' => 1], array_intersect_key(self::steps($rows['t.me|smoke|a']), ['visitors' => 0, 'visits' => 0, 'landing' => 0]));
        self::assertSame(
            ['visitors' => 1, 'visits' => 1, 'landing' => 1, 'quiz_start' => 1, 'q5' => 1, 'q15' => 0, 'q30_answered' => 0, 'quiz_finish' => 0, 'paywall_view' => 0, 'checkout_view' => 0, 'paid' => 0, 'revenue_kopecks' => 0],
            self::steps($rows['tg|smoke|b']),
        );
        self::assertSame(['visitors' => 1, 'quiz_start' => 1, 'q5' => 0], array_intersect_key(self::steps($rows['direct|smoke|b']), ['visitors' => 0, 'quiz_start' => 0, 'q5' => 0]));
    }

    public function testBotsAreExcludedEverywhere(): void
    {
        $this->rollup();
        $total = array_sum(array_map(static fn (array $r): int => is_int($r['revenue_kopecks']) ? $r['revenue_kopecks'] : 0, array_filter($this->funnel(), static fn (array $r): bool => $r['variant_key'] === '')));
        self::assertSame(5800 + 39900, $total, 'платёж бота (2900) не входит');
    }

    public function testQuestionStatsMatchTheHandCountedFixture(): void
    {
        $this->rollup();
        $rows = [];
        foreach ($this->db->all('SELECT * FROM question_stats WHERE day = ? ORDER BY position', [SummaryFixture::DAY]) as $r) {
            $rows[Row::int($r, 'position')] = $r;
        }
        // Ответили: на 1–3 пятеро (S1, S2, S4, S5, S6), на 4–5 четверо, на 6–10 трое, на 11–30 двое (S1, S5).
        self::assertSame([5, 5, 5, 4, 4, 3, 3, 3, 3, 3, 2, 2], array_map(static fn (int $p): int => Row::int($rows[$p], 'answered'), range(1, 12)));
        self::assertSame(2, Row::int($rows[30], 'answered'));
        // Отвал: S2 (10 ответов, старое) — на 11; S6 (5 ответов, старое) — на 6; S4 начато 14:30, ещё идёт.
        self::assertSame([6 => 1, 11 => 1], array_filter(array_map(static fn (array $r): int => Row::int($r, 'dropoffs'), $rows)));
        // Просмотры — уникальные посетители без бота: V1 и V2 видели 1 и 2, один V1 — 3.
        self::assertSame([1 => 2, 2 => 2, 3 => 1], array_filter(array_map(static fn (array $r): int => Row::int($r, 'views'), $rows)));
        // Время на 1-м: 2000, 4000, 8000, 10000 (нулевое S6 и бот не в счёте): ближайший ранг — 2-й и 3-й.
        self::assertSame([4, 4000, 8000], [Row::int($rows[1], 'timed'), Row::int($rows[1], 'median_ms'), Row::int($rows[1], 'p75_ms')]);
        self::assertSame([1, 3000, 3000], [Row::int($rows[2], 'timed'), Row::int($rows[2], 'median_ms'), Row::int($rows[2], 'p75_ms')]);
        self::assertSame(0, Row::int($rows[3], 'timed'));
        self::assertNull($rows[3]['median_ms']);
        // Категории: 1 — num (S1, S2, S5) против logic (S4, S6); 2 — pattern против verbal; 3 — ничья logic/pattern/verbal → по алфавиту.
        self::assertSame(['num', 'pattern', 'logic'], [$rows[1]['category'], $rows[2]['category'], $rows[3]['category']]);
    }

    public function testRunTwiceChangesNothingAndBackfillAddsDays(): void
    {
        $this->rollup();
        $first = [$this->funnel(), $this->db->all('SELECT * FROM question_stats ORDER BY day, position')];
        $this->rollup();
        self::assertSame($first, [$this->funnel(), $this->db->all('SELECT * FROM question_stats ORDER BY day, position')]);

        $summary = $this->app->get(Rollup::class)->run(3);
        self::assertSame(['2026-11-22', '2026-11-21', '2026-11-20'], $summary['days'] ?? null);
        // 21.11 по Москве: визит V5 (12:00 МСК) и прохождение V1 в 23:59:59 МСК без более раннего визита — источник unknown.
        $yesterday = $this->funnel('2026-11-21');
        self::assertSame(1, self::steps($yesterday['tg||'])['visitors']);
        self::assertSame([1, 1, 0], [self::steps($yesterday['unknown||'])['quiz_start'], self::steps($yesterday['unknown||'])['quiz_finish'], self::steps($yesterday['unknown||'])['visitors']]);
        self::assertSame([], $this->funnel('2026-11-20'));
    }

    public function testRollupRecordsWhenItLastRan(): void
    {
        self::assertNull(Rollup::lastRun($this->db));
        $this->rollup();
        self::assertSame('2026-11-22 15:00:00.000', Rollup::lastRun($this->db));
    }

    public function testOverlappingRunIsSkipped(): void
    {
        $other = new Database($this->app->get(\Iq\Infra\Config::class)->db);
        $lock = $this->db->lockName('rollup');
        self::assertSame(1, $other->one('SELECT GET_LOCK(?, 0) AS ok', [$lock])['ok'] ?? null);
        self::assertNull($this->app->get(Rollup::class)->run());
        self::assertSame([], $this->funnel(), 'пропущенный запуск ничего не пишет');
    }

    public function testSourcesBeyondTheLimitMergeIntoOther(): void
    {
        $fx = new SummaryFixture($this->db);
        for ($i = 0; $i < 60; $i++) {
            $id = sprintf('00000000-0000-4000-8000-%012d', 100 + $i);
            $fx->visitor($id);
            $fx->visit($id, '2026-11-22 09:00:00', utm: sprintf('spam%02d', $i));
        }
        $this->rollup();
        $sources = array_unique(array_map(static fn (array $r): string => Row::str($r, 'source'), array_filter($this->funnel(), static fn (array $r): bool => $r['variant_key'] === '')));
        self::assertCount(50, $sources);
        self::assertContains('other', $sources);
        self::assertContains('tg', $sources, 'крупные источники остаются');
    }
}
