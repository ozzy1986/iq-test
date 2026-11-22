<?php

declare(strict_types=1);

namespace Iq\Billing;

/**
 * Тариф — единственный источник цен. Суммы — целые копейки; клиент сумму не присылает никогда.
 * Первая оплата — пробный период, дальше подписка продлевается по полной цене.
 */
final class Plan
{
    public const string ID = 'monthly';
    public const string TITLE = 'Подписка';
    public const string CURRENCY = 'RUB';
    public const int TRIAL_AMOUNT = 2900;
    public const int TRIAL_DAYS = 7;
    public const int AMOUNT = 39900;
    public const int PERIOD_DAYS = 30;

    /** @return array{id: string, title: string, currency: string, trial_amount: int, trial_days: int, amount: int, period_days: int} */
    public static function toArray(): array
    {
        return [
            'id' => self::ID,
            'title' => self::TITLE,
            'currency' => self::CURRENCY,
            'trial_amount' => self::TRIAL_AMOUNT,
            'trial_days' => self::TRIAL_DAYS,
            'amount' => self::AMOUNT,
            'period_days' => self::PERIOD_DAYS,
        ];
    }
}
