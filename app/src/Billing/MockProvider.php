<?php

declare(strict_types=1);

namespace Iq\Billing;

/**
 * Имитация по ТЗ: карта не запрашивается, платёж всегда успешен.
 * Списания помнит только в пределах процесса (одного запроса): статус ключа из прошлого запроса
 * ему неизвестен — тогда Billing проводит «списание» заново с тем же ключом, денег при этом нет.
 */
final class MockProvider implements PaymentProvider
{
    /** @var array<string, Charge> */
    private array $charged = [];

    public function name(): string
    {
        return 'mock';
    }

    public function charge(int $amount, string $currency, string $email, string $reference, string $idempotencyKey): Charge
    {
        return $this->charged[$idempotencyKey] ??= new Charge('mock', true, null);
    }

    public function status(string $idempotencyKey): ?Charge
    {
        return $this->charged[$idempotencyKey] ?? null;
    }
}
