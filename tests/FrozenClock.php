<?php

declare(strict_types=1);

namespace Iq\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Iq\Infra\Clock;

/** Часы для тестов: время стоит, пока тест сам его не передвинет. */
final class FrozenClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(string $at = '2026-11-22 18:00:00.000')
    {
        $this->now = new DateTimeImmutable($at, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    /** Например, advance('+31 days'). */
    public function advance(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }
}
