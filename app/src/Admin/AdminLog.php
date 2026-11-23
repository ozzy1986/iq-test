<?php

declare(strict_types=1);

namespace Iq\Admin;

use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Time;

/** Журнал действий администратора (таблица admin_log). Пароли и адреса сюда не пишутся. */
final readonly class AdminLog
{
    public const string LOGIN_OK = 'login_ok';
    public const string LOGIN_FAIL = 'login_fail';
    public const string LOGOUT = 'logout';

    public function __construct(private Database $db, private Clock $clock)
    {
    }

    /** @param array<string, scalar>|null $detail */
    public function record(string $action, ?array $detail = null): void
    {
        $this->db->run(
            'INSERT INTO admin_log (at, action, detail) VALUES (?, ?, ?)',
            [
                Time::toDb($this->clock->now()),
                $action,
                $detail === null ? null : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ],
        );
    }
}
