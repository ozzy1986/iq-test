<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Analytics;

use Iq\Infra\Config;
use Iq\Infra\Database;
use Iq\Infra\Migrator;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/** Миграция 003_analytics.sql: идемпотентна и создаёт индексы под запросы приёма и отчётов. */
final class AnalyticsMigrationTest extends TestCase
{
    public function testRunningTheMigrationAgainChangesNothing(): void
    {
        $app = TestApp::boot();
        $db = $app->get(Database::class);
        $before = $this->schema($db);
        foreach (Migrator::statements((string) file_get_contents($app->get(Config::class)->path('app/migrations/003_analytics.sql'))) as $sql) {
            $db->pdo()->exec($sql);
        }
        self::assertSame($before, $this->schema($db));
    }

    public function testIndexesFromTheContractExist(): void
    {
        $db = TestApp::boot()->get(Database::class);
        $indexes = [];
        foreach ($db->all(
            "SELECT table_name AS t, index_name AS i, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS c
             FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name IN ('visits', 'analytics_events', 'test_sessions', 'question_timings', 'experiment_assignments')
             GROUP BY table_name, index_name",
        ) as $row) {
            if (is_string($row['t']) && is_string($row['c'])) {
                $indexes[] = $row['t'] . ':' . $row['c'];
            }
        }
        foreach ([
            'visits:visitor_id,last_at', 'visits:started_at', 'visits:utm_source,started_at',
            'analytics_events:at', 'analytics_events:visit_id,at', 'analytics_events:name,at',
            'test_sessions:visitor_id',
            'question_timings:session_id,question_id',
            'experiment_assignments:visitor_id,experiment',
        ] as $expected) {
            self::assertContains($expected, $indexes);
        }
    }

    /** @return list<array<string, mixed>> */
    private function schema(Database $db): array
    {
        return $db->all(
            "SELECT table_name, column_name, column_type FROM information_schema.columns
             WHERE table_schema = DATABASE() ORDER BY table_name, ordinal_position",
        );
    }
}
