<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Club;

use Iq\Infra\Config;
use Iq\Infra\Database;
use Iq\Infra\Migrator;
use Iq\Summary\Row;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/** Миграции клуба 007 и 008 (docs/PLAN-SUBSCRIPTION.md, §4): идемпотентны, дают нужные таблицы, ключи и правила. */
final class ClubSchemaTest extends TestCase
{
    private const array TABLES = [
        'profiles', 'profile_stats', 'login_tokens', 'outbox', 'job_runs',
        'runs', 'profile_skills', 'skill_history', 'daily_stats', 'training_item_stats', 'payments',
    ];

    public function testRunningTheMigrationsAgainChangesNothing(): void
    {
        $app = TestApp::boot();
        $db = $app->get(Database::class);
        $before = $this->schema($db);
        foreach (['007_club_foundation.sql', '008_runs.sql'] as $file) {
            foreach (Migrator::statements((string) file_get_contents($app->get(Config::class)->path("app/migrations/$file"))) as $sql) {
                $db->pdo()->exec($sql);
            }
        }
        self::assertSame($before, $this->schema($db));
    }

    public function testTablesHaveTheirKeys(): void
    {
        $schema = $this->schema(TestApp::boot()->get(Database::class));
        foreach ([
            'profiles:PRIMARY:id', 'profiles:ux_profiles_email:email', 'profiles:ix_profiles_remind:remind_enabled,remind_minute_utc',
            'profile_stats:PRIMARY:profile_id',
            'login_tokens:PRIMARY:token_hash', 'login_tokens:ix_login_tokens_expires:expires_at',
            'outbox:PRIMARY:id', 'outbox:ux_outbox_dedupe:dedupe_key', 'outbox:ix_outbox_due:status,send_after',
            'outbox:ix_outbox_profile:profile_id,created_at',
            'job_runs:PRIMARY:job',
            'runs:PRIMARY:id', 'runs:ux_runs_scope:profile_id,scope', 'runs:ix_runs_profile:profile_id,activity,created_at',
            'runs:ix_runs_scope:scope,status,score', 'runs:ix_runs_created:status,created_at',
            'profile_skills:PRIMARY:profile_id,skill', 'skill_history:PRIMARY:profile_id,skill,day',
            'daily_stats:PRIMARY:day', 'training_item_stats:PRIMARY:kind',
            'payments:ix_payments_session:session_id',
        ] as $key) {
            self::assertContains($key, $schema, "нет ключа $key");
        }
        foreach ([
            'profiles.remind_minute_utc:YES', 'profiles.email:YES', 'login_tokens.profile_id:YES',
            'runs.scope:YES', 'runs.state:YES', 'runs.result:YES', 'runs.valid:NO',
            'outbox.kind:NO', 'outbox.dedupe_key:YES', 'profile_stats.recent:YES',
            'payments.session_id:YES', 'payments.kind:NO',
        ] as $column) {
            self::assertContains($column, $schema, "нет столбца $column");
        }
    }

    public function testOneRunPerScopeButAnyNumberOfFreeAttempts(): void
    {
        $db = TestApp::boot()->get(Database::class);
        $profile = '11111111-1111-4111-8111-111111111111';
        $insert = static fn (string $id, ?string $scope) => $db->run(
            "INSERT INTO runs (id, profile_id, activity, scope, seed, created_at) VALUES (?, ?, 'daily', ?, 1, UTC_TIMESTAMP(3))",
            [$id, $profile, $scope],
        );
        $insert('00000000-0000-4000-8000-000000000001', null);
        $insert('00000000-0000-4000-8000-000000000002', null);
        $insert('00000000-0000-4000-8000-000000000003', 'daily:2026-12-03');
        $this->expectException(\PDOException::class);
        $insert('00000000-0000-4000-8000-000000000004', 'daily:2026-12-03');
    }

    public function testScopeIsCaseSensitive(): void
    {
        // Коды дуэлей — base32 в верхнем регистре; «duel:k7q2» и «duel:K7Q2» — разные попытки, а не дубликат.
        $db = TestApp::boot()->get(Database::class);
        $profile = '11111111-1111-4111-8111-111111111111';
        $db->run("INSERT INTO runs (id, profile_id, activity, scope, seed, created_at) VALUES (?, ?, 'duel5', 'duel:ABC', 1, UTC_TIMESTAMP(3))", ['00000000-0000-4000-8000-000000000001', $profile]);
        $db->run("INSERT INTO runs (id, profile_id, activity, scope, seed, created_at) VALUES (?, ?, 'duel5', 'duel:abc', 1, UTC_TIMESTAMP(3))", ['00000000-0000-4000-8000-000000000002', $profile]);
        self::assertSame(2, $db->one('SELECT COUNT(*) AS n FROM runs')['n'] ?? null);
    }

    public function testPaymentWithoutTestSessionIsAllowed(): void
    {
        $db = TestApp::boot()->get(Database::class);
        $db->run(
            "INSERT INTO payments (session_id, profile_id, created_at, amount, currency, provider, idempotency_key, status)
             VALUES (NULL, '11111111-1111-4111-8111-111111111111', UTC_TIMESTAMP(3), 2900, 'RUB', 'mock', '22222222-2222-4222-8222-222222222222', 'pending')",
        );
        self::assertSame('checkout', $db->one('SELECT kind FROM payments')['kind'] ?? null);
    }

    /** @return list<string> индексы «таблица:индекс:столбцы» и столбцы «таблица.столбец:NULL?» таблиц клуба */
    private function schema(Database $db): array
    {
        $in = implode(',', array_map(static fn (string $t): string => "'$t'", self::TABLES));
        $out = [];
        foreach ($db->all(
            "SELECT table_name AS t, index_name AS i, GROUP_CONCAT(column_name ORDER BY seq_in_index) AS c
             FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name IN ($in)
             GROUP BY table_name, index_name ORDER BY table_name, index_name",
        ) as $row) {
            $out[] = Row::str($row, 't') . ':' . Row::str($row, 'i') . ':' . Row::str($row, 'c');
        }
        foreach ($db->all(
            "SELECT table_name AS t, column_name AS c, is_nullable AS n, column_type AS ty, column_default AS d
             FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name IN ($in)
             ORDER BY table_name, ordinal_position",
        ) as $row) {
            $out[] = Row::str($row, 't') . '.' . Row::str($row, 'c') . ':' . Row::str($row, 'n');
            $out[] = Row::str($row, 't') . '.' . Row::str($row, 'c') . '=' . Row::str($row, 'ty') . '/' . var_export($row['d'], true);
        }
        return $out;
    }
}
