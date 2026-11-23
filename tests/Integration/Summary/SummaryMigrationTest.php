<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Summary;

use Iq\Infra\Config;
use Iq\Infra\Database;
use Iq\Infra\Migrator;
use Iq\Summary\Row;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/** Миграция 005_summaries.sql: идемпотентна, создаёт таблицы сводок и индексы под пересчёт. */
final class SummaryMigrationTest extends TestCase
{
    public function testRunningTheMigrationAgainChangesNothing(): void
    {
        $app = TestApp::boot();
        $db = $app->get(Database::class);
        $before = $this->schema($db);
        foreach (Migrator::statements((string) file_get_contents($app->get(Config::class)->path('app/migrations/005_summaries.sql'))) as $sql) {
            $db->pdo()->exec($sql);
        }
        self::assertSame($before, $this->schema($db));
        self::assertContains('daily_funnel:day,source,variant_key,variant', $before);
        self::assertContains('question_stats:day,position', $before);
        self::assertContains('test_sessions:created_at', $before);
        self::assertContains('payments:created_at', $before);
    }

    /** @return list<string> столбцы и индексы затронутых таблиц */
    private function schema(Database $db): array
    {
        $out = [];
        foreach ($db->all(
            "SELECT table_name AS t, index_name AS i, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS c
             FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name IN ('daily_funnel', 'question_stats', 'rollup_state', 'test_sessions', 'payments')
             GROUP BY table_name, index_name ORDER BY table_name, index_name",
        ) as $row) {
            $out[] = Row::str($row, 't') . ':' . Row::str($row, 'c');
        }
        foreach ($db->all("SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name IN ('daily_funnel', 'question_stats', 'rollup_state') ORDER BY table_name, ordinal_position") as $row) {
            $out[] = Row::str($row, 't') . '.' . Row::str($row, 'c');
        }
        return $out;
    }
}
