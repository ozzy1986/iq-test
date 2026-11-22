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

    /**
     * @param int $purgeOneIn в среднем раз в столько запросов лимитер сам удаляет закончившиеся окна:
     *        отдельного cron для purge() нет, а без чистки таблица растёт на строку в минуту на адрес и корзину
     */
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly Config $config,
        private readonly int $purgeOneIn = 100,
    ) {
    }

    /**
     * Засчитывает запрос. Возвращает null, если он в пределах лимита, иначе — через сколько секунд окно закончится.
     */
    public function hit(string $bucket, string $ip, int $perMinute): ?int
    {
        $now = $this->clock->now()->getTimestamp();
        $window = $now - $now % self::WINDOW;
        $key = hash_hmac('sha256', self::subject($ip), $this->config->secret . gmdate('Y-m-d', $now), true);

        // LAST_INSERT_ID(выражение) запоминает новое значение счётчика, так что отдельный SELECT не нужен.
        $this->db->run(
            'INSERT INTO rate_limits (bucket, key_hash, window_start, hits) VALUES (:b, :k, :w, LAST_INSERT_ID(1))
             ON DUPLICATE KEY UPDATE hits = LAST_INSERT_ID(hits + 1)',
            ['b' => $bucket, 'k' => $key, 'w' => $window],
        );
        $hits = $this->db->lastInsertId();
        $this->maybePurge($window);
        if ($hits <= $perMinute) {
            return null;
        }
        return max(1, $window + self::WINDOW - $now);
    }

    /** Удаляет окна, начавшиеся раньше $olderThanUnix (для cron). Возвращает число удалённых строк. */
    public function purge(int $olderThanUnix): int
    {
        return $this->db->run('DELETE FROM rate_limits WHERE window_start < :t', ['t' => $olderThanUnix])->rowCount();
    }

    /**
     * Кого считаем: IPv4 — сам адрес; IPv6 — его сеть /64 (столько обычно выдают одному клиенту,
     * и иначе лимит обходился бы сменой адреса внутри неё); IPv4, записанный как IPv6 (::ffff:a.b.c.d), — как IPv4.
     */
    private static function subject(string $ip): string
    {
        $bin = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;
        if ($bin === false || strlen($bin) !== 16) {
            return $ip;
        }
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            $v4 = inet_ntop(substr($bin, 12));
            return $v4 === false ? $ip : $v4;
        }
        return bin2hex(substr($bin, 0, 8)) . '/64';
    }

    /** Чистка по случаю: счёт этого запроса уже записан, сбой чистки (блокировка, deadlock) его не отменяет. */
    private function maybePurge(int $currentWindow): void
    {
        if ($this->purgeOneIn < 1 || random_int(1, $this->purgeOneIn) !== 1) {
            return;
        }
        try {
            // LIMIT — чтобы одна чистка не держала блокировки долго, если таблица успела разрастись.
            $this->db->run('DELETE FROM rate_limits WHERE window_start < :t LIMIT 5000', ['t' => $currentWindow]);
        } catch (\PDOException) {
            // Следующая попытка — через ~$purgeOneIn запросов.
        }
    }
}
