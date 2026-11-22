<?php

declare(strict_types=1);

namespace Iq\Billing;

/**
 * Что сделать, когда платёж подтверждён: сохранить почту на прохождении, записать payment_success.
 * Вызывается внутри транзакции подтверждения — и из запроса оплаты, и из cron reconcile.php,
 * поэтому это зависимость Billing, а не замыкание контроллера.
 */
interface PaymentListener
{
    /** @param string|null $email null — у платежа, записанного до миграции 002, почты нет */
    public function paid(string $sessionId, ?string $email, Subscription $subscription): void;
}
