<?php

declare(strict_types=1);

namespace Iq\Infra;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/** Перевод времени между БД (DATETIME(3) в UTC), API (ISO 8601) и кодом. */
final class Time
{
    private const string DB = 'Y-m-d H:i:s.v';

    public static function toDb(DateTimeInterface $t): string
    {
        return DateTimeImmutable::createFromInterface($t)->setTimezone(self::utc())->format(self::DB);
    }

    public static function fromDb(string $value): DateTimeImmutable
    {
        $t = DateTimeImmutable::createFromFormat(self::DB, $value, self::utc())
            ?: DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value, self::utc());
        if ($t === false) {
            throw new \UnexpectedValueException("Неверное время из БД: $value");
        }
        return $t;
    }

    /**
     * ISO 8601 с часовым поясом, как datetime.isoformat() в Python: 2026-11-22T18:00:00.123000+00:00,
     * а при нулевых микросекундах — без дробной части: 2026-11-22T18:00:00+00:00.
     */
    public static function toIso(DateTimeInterface $t): string
    {
        $utc = DateTimeImmutable::createFromInterface($t)->setTimezone(self::utc());
        return $utc->format($utc->format('u') === '000000' ? 'Y-m-d\TH:i:sP' : 'Y-m-d\TH:i:s.uP');
    }

    private static function utc(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }
}
