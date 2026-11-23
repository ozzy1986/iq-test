<?php

declare(strict_types=1);

namespace Iq\Maintenance;

use Iq\Http\RateLimiter;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Time;

/**
 * Ночная уборка (cron/cleanup.php): каждое прохождение занимает ~10 КБ, а создаёт его кто угодно,
 * поэтому брошенные и давно законченные прохождения без денег вокруг них не храним вечно.
 * Всё, что связано с платежами (прохождение с платежом, профиль с платежом или подпиской), не трогаем.
 * Сырые события и визиты аналитики живут 180 дней (docs/analytics.md, §6); тайминги вопросов уходят вместе
 * с прохождением (внешний ключ ON DELETE CASCADE). Посетители и назначения экспериментов остаются: без них
 * вернувшийся посетитель получил бы другой вариант.
 */
final readonly class Cleanup
{
    /** Начатое, но не законченное прохождение без платежей: через неделю его уже никто не доделает. */
    public const int STARTED_RETENTION_DAYS = 7;
    /** Законченное прохождение профиля, который ничего не платил. */
    public const int FINISHED_RETENTION_DAYS = 180;
    /** Строки лимитов старше этого уже никогда не считаются (самое длинное окно — сутки). */
    public const int RATE_LIMIT_RETENTION_DAYS = 2;
    /** Сырые события и визиты аналитики; сводки (4.6) хранятся бессрочно. */
    public const int ANALYTICS_RETENTION_DAYS = 180;
    /** Строк за один DELETE: короткие блокировки на общем хостинге. */
    public const int BATCH = 1000;

    public function __construct(
        private Database $db,
        private Clock $clock,
        private RateLimiter $rateLimiter,
    ) {
    }

    /** @return array{started: int, finished: int, rate_limits: int, analytics_events: int, visits: int} сколько строк удалено */
    public function run(): array
    {
        $now = $this->clock->now();
        $startedBefore = Time::toDb($now->modify('-' . self::STARTED_RETENTION_DAYS . ' days'));
        $finishedBefore = Time::toDb($now->modify('-' . self::FINISHED_RETENTION_DAYS . ' days'));

        $started = $this->deleteInBatches(
            "DELETE FROM test_sessions
             WHERE status = 'started' AND created_at < :t
               AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.session_id = test_sessions.id)
             LIMIT " . self::BATCH,
            $startedBefore,
        );
        $finished = $this->deleteInBatches(
            "DELETE FROM test_sessions
             WHERE status = 'finished' AND finished_at < :t
               AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.profile_id = test_sessions.profile_id)
               AND NOT EXISTS (SELECT 1 FROM subscriptions s WHERE s.profile_id = test_sessions.profile_id)
             LIMIT " . self::BATCH,
            $finishedBefore,
        );
        $rateLimits = $this->rateLimiter->purge($now->getTimestamp() - self::RATE_LIMIT_RETENTION_DAYS * 86400);

        // По индексам (at) и (started_at): каждая пачка — диапазон в начале индекса, без полного прохода.
        $analyticsBefore = Time::toDb($now->modify('-' . self::ANALYTICS_RETENTION_DAYS . ' days'));
        $events = $this->deleteInBatches('DELETE FROM analytics_events WHERE at < :t ORDER BY at LIMIT ' . self::BATCH, $analyticsBefore);
        $visits = $this->deleteInBatches('DELETE FROM visits WHERE started_at < :t ORDER BY started_at LIMIT ' . self::BATCH, $analyticsBefore);

        return ['started' => $started, 'finished' => $finished, 'rate_limits' => $rateLimits, 'analytics_events' => $events, 'visits' => $visits];
    }

    private function deleteInBatches(string $sql, string $before): int
    {
        $total = 0;
        do {
            $n = $this->db->run($sql, ['t' => $before])->rowCount();
            $total += $n;
        } while ($n === self::BATCH);
        return $total;
    }
}
