<?php

declare(strict_types=1);

namespace Iq\Http;

use Iq\Infra\Clock;
use Iq\Infra\Config;
use Iq\Infra\Database;

/**
 * Счётчики запросов в фиксированных минутных окнах (таблица rate_limits).
 * Адрес не хранится: ключ — HMAC с солью, меняющейся каждые сутки, так что и между днями адреса не связать.
 */
final class RateLimiter
{
    private const int WINDOW = 60;

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /**
     * Засчитывает запрос. Возвращает null, если он в пределах лимита, иначе — через сколько секунд окно закончится.
     */
    public function hit(string $bucket, string $ip, int $perMinute): ?int
    {
        $now = $this->clock->now()->getTimestamp();
        $window = $now - $now % self::WINDOW;
        $key = hash_hmac('sha256', $ip, $this->config->secret . gmdate('Y-m-d', $now), true);

        // LAST_INSERT_ID(выражение) запоминает новое значение счётчика, так что отдельный SELECT не нужен.
        $this->db->run(
            'INSERT INTO rate_limits (bucket, key_hash, window_start, hits) VALUES (:b, :k, :w, LAST_INSERT_ID(1))
             ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(hits + 1)',
            ['b' => $bucket, 'k' => $key, 'w' => $window],
        );
        if ($this->db->lastInsertId() <= $perMinute) {
            return null;
        }
        return max(1, $window + self::WINDOW - $now);
    }

    /** Удаляет окна, начавшиеся раньше $olderThanUnix (для cron). Возвращает число удалённых строк. */
    public function purge(int $olderThanUnix): int
    {
        return $this->db->run('DELETE FROM rate_limits WHERE window_start < :t', ['t' => $olderThanUnix])->rowCount();
    }
}
