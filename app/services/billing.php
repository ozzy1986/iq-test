<?php
// Оплата: тариф, подписки, платежи. Провайдер — имитация, пока не подключена ЮKassa.
declare(strict_types=1);

use Iq\Analytics\EventLog;
use Iq\Billing\AccessPolicy;
use Iq\Billing\Billing;
use Iq\Billing\MockProvider;
use Iq\Billing\PaymentListener;
use Iq\Billing\PaymentProvider;
use Iq\Billing\PaymentRepository;
use Iq\Billing\RecordPaymentSuccess;
use Iq\Billing\SubscriptionRepository;
use Iq\Container;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Test\TestSessionRepository;

return static function (Container $c): void {
    $c->set(SubscriptionRepository::class, static fn (Container $c) => new SubscriptionRepository($c->get(Database::class)));
    $c->set(PaymentRepository::class, static fn (Container $c) => new PaymentRepository($c->get(Database::class)));
    $c->set(AccessPolicy::class, static fn (Container $c) => new AccessPolicy($c->get(SubscriptionRepository::class), $c->get(Clock::class)));
    $c->set(PaymentProvider::class, static fn () => new MockProvider());
    // Подтверждённая оплата — почта на прохождение и payment_success; одинаково из запроса и из cron.
    $c->set(PaymentListener::class, static fn (Container $c) => new RecordPaymentSuccess(
        $c->get(TestSessionRepository::class),
        $c->get(EventLog::class),
    ));
    $c->set(Billing::class, static fn (Container $c) => new Billing(
        $c->get(Database::class),
        $c->get(SubscriptionRepository::class),
        $c->get(PaymentRepository::class),
        $c->get(AccessPolicy::class),
        $c->get(PaymentProvider::class),
        $c->get(Clock::class),
        $c->get(PaymentListener::class),
    ));
};
