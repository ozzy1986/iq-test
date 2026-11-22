<?php

declare(strict_types=1);

namespace Iq\Billing;

/**
 * Сумма к оплате не совпала с той, что видел человек (например, пробный по этой почте уже был —
 * значит, полная цена). Ничего не списано и не записано; клиент показывает новую цену и ждёт подтверждения.
 */
final class PriceChanged extends \RuntimeException
{
    public const string DETAIL = 'Цена изменилась';

    public function __construct(public readonly Offer $offer)
    {
        parent::__construct(self::DETAIL);
    }
}
