<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Billing;

use Iq\Billing\AccessPolicy;
use Iq\Billing\Plan;
use Iq\Billing\Subscription;
use Iq\Billing\SubscriptionRepository;
use Iq\Billing\SubscriptionStatus;
use Iq\Infra\Database;
use Iq\Tests\FrozenClock;
use PHPUnit\Framework\TestCase;

final class AccessPolicyTest extends TestCase
{
    private FrozenClock $clock;
    private AccessPolicy $policy;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-11-22 18:00:00');
        // Соединение ленивое: чистые методы политики БД не трогают.
        $db = new Database(['host' => '0.0.0.0', 'port' => 1, 'name' => 'none', 'user' => 'none', 'pass' => '']);
        $this->policy = new AccessPolicy(new SubscriptionRepository($db), $this->clock);
    }

    public function testNoSubscription(): void
    {
        self::assertFalse($this->policy->hasAccess(null));
        self::assertSame([
            'plan' => Plan::toArray(),
            'offer' => ['trial' => true, 'amount' => 2900, 'days' => 7],
            'subscription' => null,
            'access' => false,
        ], $this->policy->view(null));
    }

    public function testCanceledKeepsAccessUntilPeriodEndThenFullPrice(): void
    {
        $now = $this->clock->now();
        $sub = new Subscription(1, 'p', 'monthly', SubscriptionStatus::Canceled, $now, $now->modify('+7 days'), $now);
        self::assertTrue($this->policy->hasAccess($sub));
        $view = $this->policy->view($sub);
        self::assertTrue($view['access']);
        self::assertSame($sub->toArray($now), $view['subscription']);

        $this->clock->advance('+7 days');
        self::assertFalse($this->policy->hasAccess($sub));
        self::assertFalse($this->policy->view($sub)['access']);
        self::assertSame(['trial' => false, 'amount' => 39900, 'days' => 30], $this->policy->offer($sub)->toArray());
    }
}
