<?php

declare(strict_types=1);

namespace Iq\Billing;

/** Имитация по ТЗ: карта не запрашивается, платёж всегда успешен. */
final class MockProvider implements PaymentProvider
{
    public function charge(int $amount, string $currency, string $email, string $reference, string $idempotencyKey): Charge
    {
        return new Charge('mock', true, null);
    }
}
