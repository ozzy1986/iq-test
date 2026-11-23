<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Maintenance;

use Iq\Container;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Maintenance\Cleanup;
use Iq\Tests\FrozenClock;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

final class CleanupTest extends TestCase
{
    private const NOW = '2026-11-22 12:00:00.000';

    private Container $app;
    private Database $db;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->instance(Clock::class, new FrozenClock(self::NOW));
        $this->db = $this->app->get(Database::class);
    }

    private static function id(int $n): string
    {
        return sprintf('%036d', $n);
    }

    private function session(int $n, string $status, string $daysAgo, int $profile): void
    {
        $at = gmdate('Y-m-d H:i:s', (int) strtotime(self::NOW . ' UTC') - (int) ((float) $daysAgo * 86400));
        $this->db->run(
            'INSERT INTO test_sessions (id, profile_id, created_at, finished_at, status, questions, answers) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [self::id($n), self::id(1000 + $profile), $at, $status === 'finished' ? $at : null, $status, '[]', '{}'],
        );
    }

    private function payment(int $sessionN, int $profile): void
    {
        $this->db->run(
            "INSERT INTO payments (session_id, profile_id, created_at, amount, provider, idempotency_key, status)
             VALUES (?, ?, '2026-11-01 00:00:00', 2900, 'fake', ?, 'succeeded')",
            [self::id($sessionN), self::id(1000 + $profile), self::id(5000 + $sessionN)],
        );
    }

    /** @return list<int> номера оставшихся прохождений */
    private function remaining(): array
    {
        return array_map(
            static fn (array $r): int => is_string($r['id']) ? (int) $r['id'] : -1,
            $this->db->all('SELECT id FROM test_sessions ORDER BY id'),
        );
    }

    public function testDeletesOnlyStaleUnpaidSessions(): void
    {
        $this->session(1, 'started', '8', 1);     // брошено, старое — удалить
        $this->session(2, 'started', '6.5', 2);   // свежее — оставить
        $this->session(3, 'started', '30', 3);    // старое, но с платежом — оставить
        $this->payment(3, 3);
        $this->session(4, 'finished', '181', 4);  // старое законченное без платежей — удалить
        $this->session(5, 'finished', '179', 5);  // свежее законченное — оставить
        $this->session(6, 'finished', '400', 6);  // профиль платил (другим прохождением) — оставить
        $this->session(7, 'started', '1', 6);
        $this->payment(7, 6);
        $this->session(8, 'started', '10', 4);    // начатое профиля 4: удаляется по своему сроку

        $summary = $this->app->get(Cleanup::class)->run();

        self::assertSame(['started' => 2, 'finished' => 1], ['started' => $summary['started'], 'finished' => $summary['finished']]);
        self::assertSame([2, 3, 5, 6, 7], $this->remaining());
    }

    /** Платёж в pending (ждёт cron reconcile.php) держит прохождение так же, как завершённый: иначе сверке нечего подтверждать. */
    public function testKeepsSessionsWithAPendingPayment(): void
    {
        $this->session(1, 'finished', '400', 1);
        $this->session(2, 'started', '30', 2);
        foreach ([[1, 1], [2, 2]] as [$session, $profile]) {
            $this->db->run(
                "INSERT INTO payments (session_id, profile_id, created_at, amount, period_days, provider, idempotency_key, status)
                 VALUES (?, ?, '2026-11-01 00:00:00', 2900, 7, 'fake', ?, 'pending')",
                [self::id($session), self::id(1000 + $profile), self::id(5000 + $session)],
            );
        }
        self::assertSame(['started' => 0, 'finished' => 0], array_intersect_key($this->app->get(Cleanup::class)->run(), ['started' => 0, 'finished' => 0]));
        self::assertSame([1, 2], $this->remaining());
    }

    public function testKeepsFinishedSessionsOfProfilesWithASubscription(): void
    {
        $this->session(1, 'finished', '300', 1);
        $this->db->run(
            "INSERT INTO subscriptions (profile_id, plan, status, started_at, current_period_end) VALUES (?, 'monthly', 'active', '2026-10-01 00:00:00', '2026-12-01 00:00:00')",
            [self::id(1001)],
        );
        $this->app->get(Cleanup::class)->run();
        self::assertSame([1], $this->remaining());
    }

    public function testWorksInBatchesAndRepeatsUntilDone(): void
    {
        $n = Cleanup::BATCH * 2 + 5;
        $this->db->run('SET SESSION cte_max_recursion_depth = 10000');
        $this->db->run(
            "INSERT INTO test_sessions (id, profile_id, created_at, status, questions, answers)
             SELECT UUID(), UUID(), '2026-01-01 00:00:00', 'started', '[]', '{}'
             FROM (WITH RECURSIVE s(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM s WHERE i < $n) SELECT i FROM s) t",
        );
        self::assertSame($n, $this->app->get(Cleanup::class)->run()['started']);
        self::assertSame([], $this->remaining());
    }

    public function testPurgesRateLimitsOlderThanTwoDaysButKeepsRecentOnes(): void
    {
        $now = (int) strtotime(self::NOW . ' UTC');
        $insert = 'INSERT INTO rate_limits (bucket, key_hash, window_start, hits) VALUES (?, ?, ?, 1)';
        $this->db->run($insert, ['create', str_repeat('a', 32), $now - 3 * 86400]);
        $this->db->run($insert, ['create', str_repeat('b', 32), $now - 86400 - 3600]);
        $this->db->run($insert, ['create_day', str_repeat('c', 32), $now - 3600]);

        self::assertSame(1, $this->app->get(Cleanup::class)->run()['rate_limits']);
        $row = $this->db->one('SELECT COUNT(*) AS n FROM rate_limits');
        self::assertSame(2, $row['n'] ?? null);    }

    public function testSecondRunDeletesNothing(): void
    {
        $this->session(1, 'started', '8', 1);
        $cleanup = $this->app->get(Cleanup::class);
        $cleanup->run();
        self::assertSame(['started' => 0, 'finished' => 0, 'rate_limits' => 0, 'analytics_events' => 0, 'visits' => 0], $cleanup->run());
    }

    private function daysAgo(float $days): string
    {
        return gmdate('Y-m-d H:i:s', (int) strtotime(self::NOW . ' UTC') - (int) ($days * 86400));
    }

    private function visit(float $daysAgo): int
    {
        $at = $this->daysAgo($daysAgo);
        $this->db->run(
            "INSERT INTO visits (visitor_id, started_at, last_at, landing_path, device, os, browser, events)
             VALUES ('6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b', ?, ?, '/', 'mobile', 'ios', 'safari', 1)",
            [$at, $at],
        );
        $visitId = $this->db->lastInsertId();
        $this->db->run(
            "INSERT INTO analytics_events (visit_id, visitor_id, at, name) VALUES (?, '6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b', ?, 'page_view')",
            [$visitId, $at],
        );
        return $visitId;
    }

    public function testDeletesAnalyticsOlderThan180DaysButKeepsVisitorsAndAssignments(): void
    {
        $old = $this->visit(181);
        $fresh = $this->visit(179);
        $this->db->run("INSERT INTO visitors (id, first_seen, last_seen, is_bot, first_visit_id) VALUES ('6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b', ?, ?, 0, ?)", [$this->daysAgo(181), $this->daysAgo(179), $old]);
        $this->db->run("INSERT INTO experiment_assignments (visitor_id, experiment, variant, assigned_at) VALUES ('6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b', 'smoke', 'a', ?)", [$this->daysAgo(400)]);

        $summary = $this->app->get(Cleanup::class)->run();

        self::assertSame(['analytics_events' => 1, 'visits' => 1], ['analytics_events' => $summary['analytics_events'], 'visits' => $summary['visits']]);
        self::assertSame([['id' => $fresh]], $this->db->all('SELECT id FROM visits'));
        self::assertSame([['visit_id' => $fresh]], $this->db->all('SELECT visit_id FROM analytics_events'));
        self::assertSame(['n' => 1], $this->db->one('SELECT COUNT(*) AS n FROM visitors'));
        self::assertSame(['n' => 1], $this->db->one('SELECT COUNT(*) AS n FROM experiment_assignments'));
    }

    public function testAnalyticsEventsAreDeletedInBatches(): void
    {
        $n = Cleanup::BATCH * 2 + 3;
        $this->db->run('SET SESSION cte_max_recursion_depth = 10000');
        $this->db->run(
            "INSERT INTO analytics_events (visit_id, visitor_id, at, name)
             SELECT 1, '6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b', '2026-01-01 00:00:00', 'click'
             FROM (WITH RECURSIVE s(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM s WHERE i < $n) SELECT i FROM s) t",
        );
        self::assertSame($n, $this->app->get(Cleanup::class)->run()['analytics_events']);
        self::assertSame(['n' => 0], $this->db->one('SELECT COUNT(*) AS n FROM analytics_events'));
    }

    public function testQuestionTimingsOfDeletedSessionsGoAway(): void
    {
        $this->session(1, 'started', '8', 1);   // удаляется
        $this->session(2, 'started', '1', 2);   // остаётся
        foreach ([1, 2] as $n) {
            $this->db->run("INSERT INTO question_timings (session_id, question_id, ms_active, answers_count) VALUES (?, 'q1', 1000, 1)", [self::id($n)]);
        }
        $this->app->get(Cleanup::class)->run();
        self::assertSame([['session_id' => self::id(2)]], $this->db->all('SELECT session_id FROM question_timings'));
    }
}
