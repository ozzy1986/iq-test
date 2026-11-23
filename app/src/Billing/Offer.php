<?php

declare(strict_types=1);

namespace Iq\Billing;

/** Что человек заплатит сейчас. Создаётся только из тарифа или из записанного платежа — других источников суммы нет. */
final readonly class Offer
{
    private function __construct(
        public bool $trial,
        public int $amount,
        public int $days,
    ) {
    }

    /**
     * Пробный период даётся один раз: любая подписка профиля в прошлом (даже отменённая) — сразу полная цена.
     * $emailHasPaid — по этой почте уже был успешный платёж (с любого профиля): новая cookie пробный не возвращает.
     */
    public static function for(?Subscription $subscription, bool $emailHasPaid = false): self
    {
        return $subscription === null && !$emailHasPaid
            ? new self(true, Plan::TRIAL_AMOUNT, Plan::TRIAL_DAYS)
            : new self(false, Plan::AMOUNT, Plan::PERIOD_DAYS);
    }

    /**
     * Предложение, по которому уже записан платёж (pending): подтверждение открывает ровно оплаченный срок,
     * даже если тариф с тех пор изменился. Пробный — как у Subscription::isTrial: срок не длиннее пробного.
     */
    public static function ofPayment(int $amount, int $days): self
    {
        if ($amount <= 0 || $days <= 0) {
            throw new \InvalidArgumentException("Платёж без суммы или срока: $amount коп., $days дн.");
        }
        return new self($days <= Plan::TRIAL_DAYS, $amount, $days);
    }

    /** @return array{trial: bool, amount: int, days: int} */
    public function toArray(): array
    {
        return ['trial' => $this->trial, 'amount' => $this->amount, 'days' => $this->days];
    }
}
