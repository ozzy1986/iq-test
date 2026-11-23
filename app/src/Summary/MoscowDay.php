<?php

declare(strict_types=1);

namespace Iq\Summary;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Iq\Infra\Time;

/**
 * Календарный день по Москве. В России нет перехода на летнее время, поэтому Москва — это ровно UTC+3 круглый год,
 * и границы дня в UTC считаются арифметикой: день D — от «D 00:00 МСК» = «D-1 21:00 UTC» до «D+1 00:00 МСК».
 * Так сводки не зависят от таблиц часовых поясов MySQL (на общем хостинге их может не быть).
 */
final readonly class MoscowDay
{
    public const int OFFSET_HOURS = 3;

    private function __construct(public string $date)
    {
    }

    /** @throws \InvalidArgumentException если строка — не существующая дата вида YYYY-MM-DD */
    public static function of(string $date): self
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new \InvalidArgumentException("Неверная дата: $date");
        }
        return new self($date);
    }

    /** День по Москве, в который попадает момент $utc. */
    public static function containing(DateTimeInterface $utc): self
    {
        $moscow = DateTimeImmutable::createFromInterface($utc)->setTimezone(new DateTimeZone('UTC'))->modify('+' . self::OFFSET_HOURS . ' hours');
        return new self($moscow->format('Y-m-d'));
    }

    public function plusDays(int $days): self
    {
        return self::of($this->midnight()->modify(sprintf('%+d days', $days))->format('Y-m-d'));
    }

    /** Начало дня в UTC, формат DATETIME(3). */
    public function startUtc(): string
    {
        return Time::toDb($this->midnight()->modify('-' . self::OFFSET_HOURS . ' hours'));
    }

    /** Начало следующего дня в UTC (правая граница, не включается). */
    public function endUtc(): string
    {
        return Time::toDb($this->midnight()->modify('+1 day')->modify('-' . self::OFFSET_HOURS . ' hours'));
    }

    /** Разница в днях: $other − $this. */
    public function daysTo(self $other): int
    {
        return (int) $this->midnight()->diff($other->midnight())->format('%r%a');
    }

    private function midnight(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->date . ' 00:00:00', new DateTimeZone('UTC'));
    }
}
