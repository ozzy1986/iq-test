<?php

declare(strict_types=1);

namespace Iq\Billing;

/** Ответ провайдера на списание. */
final readonly class Charge
{
    public function __construct(
        public string $provider,
        public bool $succeeded,
        public ?string $providerPaymentId = null,
    ) {
    }
}
