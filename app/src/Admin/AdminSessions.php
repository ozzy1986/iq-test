<?php

declare(strict_types=1);

namespace Iq\Admin;

use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Time;

/**
 * Серверные сессии входа (таблица admin_sessions). Выход и новый вход отзывают сессию на сервере,
 * так что сохранённая копия cookie перестаёт действовать сразу, а не через 12 часов.
 *
 * В базе — HMAC значения cookie с ключом, выведенным из секрета под это назначение: утечка таблицы
 * не даёт действующей cookie, а вставка своей строки (SQL-инъекция где-то ещё) без секрета не даёт входа.
 * HMAC берётся от строки cookie как есть, без декодирования base64: иначе неканонические записи
 * (другие младшие биты последнего символа) были бы той же сессией.
 */
final readonly class AdminSessions
{
    /** Ровно 32 байта в base64url без «=». */
    private const string TOKEN = '/^[A-Za-z0-9_-]{43}$/D';

    private string $key;

    public function __construct(private Database $db, private Clock $clock, string $secret)
    {
        $this->key = hash_hmac('sha256', 'admin-session', $secret, true);
    }

    /** Новая сессия на 12 часов. Заодно удаляет закончившиеся: вход редкий, отдельный cron не нужен. */
    public function start(): AdminSession
    {
        $now = $this->clock->now();
        $this->db->run('DELETE FROM admin_sessions WHERE expires_at <= ?', [Time::toDb($now)]);

        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expiresAt = $now->modify('+' . AdminCookie::MAX_AGE . ' seconds');
        $this->db->run(
            'INSERT INTO admin_sessions (id_hash, created_at, expires_at) VALUES (?, ?, ?)',
            [$this->hash($token), Time::toDb($now), Time::toDb($expiresAt)],
        );
        return new AdminSession($token, $expiresAt);
    }

    /** Живая сессия по значению cookie; неверный формат, чужое значение, истёкшая или отозванная — null. */
    public function find(?string $token): ?AdminSession
    {
        if ($token === null || preg_match(self::TOKEN, $token) !== 1) {
            return null;
        }
        $row = $this->db->one(
            'SELECT expires_at FROM admin_sessions WHERE id_hash = ? AND revoked_at IS NULL AND expires_at > ?',
            [$this->hash($token), Time::toDb($this->clock->now())],
        );
        $expires = $row['expires_at'] ?? null;
        return is_string($expires) ? new AdminSession($token, Time::fromDb($expires)) : null;
    }

    public function revoke(AdminSession $session): void
    {
        $this->db->run(
            'UPDATE admin_sessions SET revoked_at = ? WHERE id_hash = ? AND revoked_at IS NULL',
            [Time::toDb($this->clock->now()), $this->hash($session->token)],
        );
    }

    private function hash(string $token): string
    {
        return hash_hmac('sha256', $token, $this->key, true);
    }
}
