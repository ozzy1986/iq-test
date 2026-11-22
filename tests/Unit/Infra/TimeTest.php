<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Infra;

use Iq\Infra\Time;
use PHPUnit\Framework\TestCase;

/** Формат времени в API совпадает с datetime.isoformat() Python-версии. */
final class TimeTest extends TestCase
{
    public function testIsoKeepsMicrosecondsWhenPresent(): void
    {
        self::assertSame('2026-11-22T18:00:00.123000+00:00', Time::toIso(new \DateTimeImmutable('2026-11-22 18:00:00.123', new \DateTimeZone('UTC'))));
    }

    public function testIsoOmitsZeroFraction(): void
    {
        self::assertSame('2026-11-22T12:00:00+00:00', Time::toIso(new \DateTimeImmutable('2026-11-22T15:00:00+03:00')));
    }

    public function testDbRoundTrip(): void
    {
        $t = new \DateTimeImmutable('2026-11-22 18:00:00.250', new \DateTimeZone('UTC'));
        self::assertEquals($t, Time::fromDb(Time::toDb($t)));
    }
}
