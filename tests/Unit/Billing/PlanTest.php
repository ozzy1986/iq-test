<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Billing;

use Iq\Billing\Plan;
use PHPUnit\Framework\TestCase;

final class PlanTest extends TestCase
{
    public function testMatchesApiPlanObjectExactly(): void
    {
        // Порядок ключей тоже часть контракта: фронтенд и снапшоты сравнивают JSON как есть.
        self::assertSame(
            '{"id":"monthly","title":"Подписка","currency":"RUB","trial_amount":2900,"trial_days":7,"amount":39900,"period_days":30}',
            json_encode(Plan::toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }
}
