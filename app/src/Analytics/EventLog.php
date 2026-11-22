<?php

declare(strict_types=1);

namespace Iq\Analytics;

use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Time;

/** Шаги воронки (таблица events). Пишется в той же транзакции, что и само действие. */
final readonly class EventLog
{
    /** События, которые может прислать браузер; остальные пишет только сервер. */
    public const array CLIENT_EVENTS = ['landing_view', 'paywall_view', 'checkout_view'];

    public function __construct(private Database $db, private Clock $clock)
    {
    }

    public function track(string $name, ?string $sessionId = null): void
    {
        $this->db->run(
            'INSERT INTO events (created_at, session_id, name) VALUES (?, ?, ?)',
            [Time::toDb($this->clock->now()), $sessionId, $name],
        );
    }
}
