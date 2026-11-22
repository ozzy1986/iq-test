<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

use DateTimeImmutable;
use Iq\Infra\Clock;

/**
 * Часы, которые тест двигает сам: для истечения подписки и границ периода.
 * Подменяют системные через Container::instance(Clock::class, ...).
 */
final class FrozenClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(string $at)
    {
        $this->now = new DateTimeImmutable($at);
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    /** Сдвигает время относительным выражением, например «+7 days» или «+1 second». */
    public function advance(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }
}
