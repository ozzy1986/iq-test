<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

use Iq\Billing\Charge;
use Iq\Billing\PaymentProvider;

/** Провайдер для тестов: запоминает каждое списание и отвечает так, как скажет тест. */
final class ScriptedProvider implements PaymentProvider
{
    public bool $succeed = true;
    /** @var list<array{amount: int, currency: string, email: string, reference: string, key: string}> */
    public array $calls = [];

    public function charge(int $amount, string $currency, string $email, string $reference, string $idempotencyKey): Charge
    {
        $this->calls[] = ['amount' => $amount, 'currency' => $currency, 'email' => $email, 'reference' => $reference, 'key' => $idempotencyKey];
        return new Charge('scripted', $this->succeed, $this->succeed ? 'sp-' . count($this->calls) : null);
    }
}
