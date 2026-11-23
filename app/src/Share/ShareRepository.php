<?php

declare(strict_types=1);

namespace Iq\Share;

use Iq\Infra\Database;
use Iq\Infra\Time;

/** Публичные идентификаторы прохождений (test_sessions.share_id, миграция 006). */
final readonly class ShareRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Идентификатор прохождения; если его ещё нет — выдаёт. Идемпотентно и при гонке: UPDATE ... WHERE share_id IS NULL
     * сработает только у одного запроса, остальные прочитают уже записанное.
     */
    public function ensure(string $sessionId): string
    {
        $this->db->run('UPDATE test_sessions SET share_id = ? WHERE id = ? AND share_id IS NULL', [ShareId::generate(), $sessionId]);
        $row = $this->db->one('SELECT share_id FROM test_sessions WHERE id = ?', [$sessionId]);
        $id = $row['share_id'] ?? null;
        if (!is_string($id)) {
            throw new \LogicException('Нет прохождения для ссылки «поделиться»');
        }
        return $id;
    }

    public function find(string $shareId): ?SharedResult
    {
        if (!ShareId::isValid($shareId)) {
            return null;
        }
        $row = $this->db->one(
            "SELECT iq, percentile, finished_at FROM test_sessions WHERE share_id = ? AND status = 'finished'",
            [$shareId],
        );
        if ($row === null || !is_int($row['iq'] ?? null) || !is_int($row['percentile'] ?? null) || !is_string($row['finished_at'] ?? null)) {
            return null;
        }
        return new SharedResult($shareId, $row['iq'], $row['percentile'], Time::fromDb($row['finished_at']));
    }
}
