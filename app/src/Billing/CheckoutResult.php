<?php

declare(strict_types=1);

namespace Iq\Billing;

/** Итог оформления: подписка после него и было ли списание (повторный клик — не было). */
final readonly class CheckoutResult
{
    public function __construct(
        public Subscription $subscription,
        public bool $charged,
        /** По какому предложению списали; null, если доступ уже был и списания не было. */
        public ?Offer $offer = null,
        public ?int $paymentId = null,
    ) {
    }
}
