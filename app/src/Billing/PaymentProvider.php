<?php

declare(strict_types=1);

namespace Iq\Billing;

/**
 * Платёжный провайдер за абстракцией: сервис оплаты зависит от интерфейса, а не от реализации.
 * $idempotencyKey передаётся провайдеру как есть, чтобы повтор запроса не стал вторым списанием и у него.
 */
interface PaymentProvider
{
    /** @param int $amount копейки */
    public function charge(int $amount, string $currency, string $email, string $reference, string $idempotencyKey): Charge;
}
