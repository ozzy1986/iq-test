<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Billing;

use DateTimeImmutable;
use Iq\Billing\Offer;
use Iq\Billing\Plan;
use Iq\Billing\Subscription;
use Iq\Billing\SubscriptionStatus;
use PHPUnit\Framework\TestCase;

final class OfferTest extends TestCase
{
    public function testNoSubscriptionEverMeansTrial(): void
    {
        $offer = Offer::for(null);
        self::assertTrue($offer->trial);
        self::assertSame(Plan::TRIAL_AMOUNT, $offer->amount);
        self::assertSame(Plan::TRIAL_DAYS, $offer->days);
        self::assertSame(['trial' => true, 'amount' => 2900, 'days' => 7], $offer->toArray());
    }

    /** Пробный период — один раз: даже отменённая или истёкшая подписка означает полную цену. */
    public function testAnyPastSubscriptionMeansFullPrice(): void
    {
        foreach ([SubscriptionStatus::Active, SubscriptionStatus::Canceled] as $status) {
            $sub = new Subscription(1, 'p', 'monthly', $status, new DateTimeImmutable('2020-01-01'), new DateTimeImmutable('2020-01-08'), null);
            self::assertSame(['trial' => false, 'amount' => 39900, 'days' => 30], Offer::for($sub)->toArray());
        }
    }
}
