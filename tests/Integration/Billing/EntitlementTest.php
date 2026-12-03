<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

use Iq\Billing\AccessPolicy;
use Iq\Billing\Feature;
use Iq\Billing\Offer;
use Iq\Billing\SubscriptionRepository;
use Iq\Infra\Clock;
use Iq\Tests\FrozenClock;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/** Доступ к функциям клуба — одна точка: AccessPolicy::entitlementOf / allows (docs/PLAN-SUBSCRIPTION.md, §3.4). */
final class EntitlementTest extends TestCase
{
    private const string P = '11111111-1111-4111-8111-111111111111';

    private FrozenClock $clock;
    private AccessPolicy $policy;
    private SubscriptionRepository $subscriptions;

    protected function setUp(): void
    {
        $app = TestApp::boot();
        $this->clock = new FrozenClock('2026-12-03 10:00:00');
        $app->instance(Clock::class, $this->clock);
        $this->policy = $app->get(AccessPolicy::class);
        $this->subscriptions = $app->get(SubscriptionRepository::class);
    }

    public function testNoSubscriptionAllowsNothing(): void
    {
        $e = $this->policy->entitlementOf(self::P);
        self::assertFalse($e->active);
        self::assertNull($e->own);
        self::assertNull($e->viaOwnerId);
        foreach (Feature::cases() as $feature) {
            self::assertFalse($this->policy->allows(self::P, $feature), $feature->name);
            self::assertFalse($e->allows($feature), $feature->name);
        }
    }

    public function testActiveSubscriptionAllowsEverythingUntilThePeriodEnds(): void
    {
        $this->subscriptions->activate(self::P, Offer::for(null), $this->clock->now());
        $e = $this->policy->entitlementOf(self::P);
        self::assertTrue($e->active);
        self::assertSame(self::P, $e->own?->profileId);
        self::assertNull($e->viaOwnerId);
        foreach (Feature::cases() as $feature) {
            self::assertTrue($this->policy->allows(self::P, $feature), $feature->name);
        }

        // Отменённая работает до конца оплаченного периода, потом — нет.
        $this->subscriptions->cancel(self::P, $this->clock->now());
        self::assertTrue($this->policy->allows(self::P, Feature::Training));
        $this->clock->advance('+7 days');
        self::assertFalse($this->policy->allows(self::P, Feature::Training));
        self::assertNotNull($this->policy->entitlementOf(self::P)->own, 'истёкшая подписка — всё ещё своя, но без доступа');
    }
}
