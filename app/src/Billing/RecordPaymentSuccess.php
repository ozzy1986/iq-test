<?php

declare(strict_types=1);

namespace Iq\Billing;

use Iq\Analytics\EventLog;
use Iq\Test\TestSessionRepository;

/** Подтверждённая оплата: почта — на прохождение, событие воронки payment_success. */
final readonly class RecordPaymentSuccess implements PaymentListener
{
    public function __construct(
        private TestSessionRepository $sessions,
        private EventLog $events,
    ) {
    }

    public function paid(string $sessionId, ?string $email, Subscription $subscription): void
    {
        if ($email !== null) {
            $this->sessions->setEmail($sessionId, $email);
        }
        $this->events->track('payment_success', $sessionId);
    }
}
