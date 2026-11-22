<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Http\Middleware;

use DateTimeImmutable;
use Iq\Infra\Clock;

/** Часы, которые тест переводит вручную. */
final class MutableClock implements Clock
{
    public function __construct(public int $unix)
    {
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $this->unix);
    }
}
