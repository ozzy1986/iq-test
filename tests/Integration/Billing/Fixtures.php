<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

use Iq\Container;
use Iq\Infra\Config;
use Iq\Infra\Database;
use Iq\Infra\Time;
use Iq\Infra\Uuid;

/** Данные, без которых платёж не записать: прохождение теста (на него ссылается payments.session_id). */
final class Fixtures
{
    public static function finishedSession(Database $db, string $profileId): string
    {
        $id = Uuid::v4();
        $now = Time::toDb(new \DateTimeImmutable('2026-11-22 17:45:00', new \DateTimeZone('UTC')));
        // Завершённое прохождение всегда с результатом: из него строится бесплатное превью в SessionState.
        $breakdown = '{"pattern":{"correct":6,"total":12},"num":{"correct":4,"total":8},'
            . '"logic":{"correct":3,"total":5},"verbal":{"correct":2,"total":5}}';
        $db->run(
            "INSERT INTO test_sessions (id, profile_id, created_at, finished_at, status, questions, answers, correct, iq, iq_margin, percentile, breakdown)
             VALUES (?, ?, ?, ?, 'finished', '[]', '{}', 15, 100, 7, 50, ?)",
            [$id, $profileId, $now, $now, $breakdown],
        );
        return $id;
    }

    /** Второе, независимое соединение с той же базой — как у параллельного запроса. */
    public static function secondConnection(Container $app): Database
    {
        return new Database($app->get(Config::class)->db);
    }

    public static function count(Database $db, string $table, string $profileId): int
    {
        $row = $db->one("SELECT COUNT(*) AS n FROM `$table` WHERE profile_id = ?", [$profileId]);
        return is_int($row['n'] ?? null) ? $row['n'] : -1;
    }
}
