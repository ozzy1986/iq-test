<?php

declare(strict_types=1);

namespace Iq\Billing;

/**
 * Статус платежа — конечный автомат: из pending можно перейти в один из конечных статусов, и только раз.
 * Повторный или запоздавший webhook не должен превратить списанный платёж в отменённый и наоборот.
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';

    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }

    public function canTransitionTo(self $to): bool
    {
        return $this === self::Pending && $to->isFinal();
    }

    /** @throws \DomainException на запрещённом переходе */
    public function transitionTo(self $to): self
    {
        if (!$this->canTransitionTo($to)) {
            throw new \DomainException("Запрещённый переход статуса платежа: {$this->value} → {$to->value}");
        }
        return $to;
    }
}
