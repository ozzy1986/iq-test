<?php

declare(strict_types=1);

namespace Iq\Billing;

/** Что человек заплатит сейчас. Создаётся только из тарифа — других источников суммы нет. */
final readonly class Offer
{
    private function __construct(
        public bool $trial,
        public int $amount,
        public int $days,
    ) {
    }

    /** Пробный период даётся один раз: любая подписка в прошлом (даже отменённая) — сразу полная цена. */
    public static function for(?Subscription $subscription): self
    {
        return $subscription === null
            ? new self(true, Plan::TRIAL_AMOUNT, Plan::TRIAL_DAYS)
            : new self(false, Plan::AMOUNT, Plan::PERIOD_DAYS);
    }

    /** @return array{trial: bool, amount: int, days: int} */
    public function toArray(): array
    {
        return ['trial' => $this->trial, 'amount' => $this->amount, 'days' => $this->days];
    }
}
