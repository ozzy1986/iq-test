<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

/**
 * Подписка и время: пробный период, граница периода, отмена, возврат пользователя.
 * Часы замораживаются через FrozenClock — реальное время тесты не трогают.
 */
final class SubscriptionTest extends ApiTestCase
{
    public function testTrialSubscriptionStartsNowAndRunsSevenDays(): void
    {
        $this->freezeClock();
        $paid = $this->paidSession(true);

        $subscription = self::arrAt($paid, 'subscription');
        self::assertSame('2026-11-22T12:00:00+00:00', $subscription['started_at']);
        self::assertSame('2026-11-29T12:00:00+00:00', $subscription['current_period_end']);
        self::assertTrue($subscription['trial']);
    }

    public function testAccessStaysOpenUntilOneSecondBeforePeriodEnd(): void
    {
        $clock = $this->freezeClock();
        $id = self::idOf($this->paidSession(true));

        $clock->advance('+7 days -1 second');
        self::assertTrue(self::boolAt($this->state($id), 'access'));
        self::assertSame(200, $this->send('GET', "/api/sessions/$id/result")->status);
    }

    public function testAccessEndsExactlyWhenThePeriodEnds(): void
    {
        $clock = $this->freezeClock();
        $id = self::idOf($this->paidSession(true));

        $clock->advance('+7 days');
        $state = $this->state($id);
        self::assertFalse(self::boolAt($state, 'access'));
        self::assertFalse(self::boolAt(self::arrAt($state, 'subscription'), 'active'));
        $this->assertError($this->send('GET', "/api/sessions/$id/result"), 402, 'Результат доступен по подписке');
    }

    public function testCanceledSubscriptionKeepsAccessUntilPeriodEnd(): void
    {
        $clock = $this->freezeClock();
        $id = self::idOf($this->paidSession(true));

        $canceled = $this->decode($this->send('POST', "/api/sessions/$id/subscription/cancel"));
        self::assertSame('canceled', self::arrAt($canceled, 'subscription')['status']);
        self::assertTrue(self::boolAt($canceled, 'access'));

        $clock->advance('+6 days');
        self::assertSame(200, $this->send('GET', "/api/sessions/$id/result")->status);

        $clock->advance('+1 day +1 second');
        self::assertSame(402, $this->send('GET', "/api/sessions/$id/result")->status);
    }

    public function testCancelIsIdempotentAndRecordsOneEvent(): void
    {
        $this->freezeClock();
        $id = self::idOf($this->paidSession(true));

        $first = $this->send('POST', "/api/sessions/$id/subscription/cancel");
        $second = $this->send('POST', "/api/sessions/$id/subscription/cancel");
        self::assertSame(200, $first->status);
        self::assertSame(200, $second->status);
        self::assertSame('canceled', self::arrAt($this->decode($second), 'subscription')['status']);
        self::assertSame(1, $this->eventCount('subscription_cancel', $id));
    }

    public function testCancelWithoutSubscriptionIs404(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $this->assertError($this->send('POST', "/api/sessions/$id/subscription/cancel"), 404, 'Подписки нет');
    }

    public function testReturningUserPaysFullPriceAfterTrialWasUsed(): void
    {
        $clock = $this->freezeClock();
        $this->paidSession(true);
        $clock->advance('+8 days');

        $second = $this->finishedSession(true);  // тот же браузер — тот же профиль
        self::assertSame(self::FULL_OFFER, $second['offer']);

        $id = self::idOf($second);
        $paid = $this->decode($this->checkout($id));
        $subscription = self::arrAt($paid, 'subscription');
        self::assertFalse($subscription['trial']);
        self::assertSame('2026-11-30T12:00:00+00:00', $subscription['started_at']);
        self::assertSame('2026-12-30T12:00:00+00:00', $subscription['current_period_end']);

        $amounts = array_column($this->paymentRows($id), 'amount');
        self::assertSame([39900], $amounts);
    }

    public function testTrialIsNotGrantedAgainToTheSameProfile(): void
    {
        $this->paidSession(true);
        $again = $this->finishedSession(true);
        self::assertSame(self::FULL_OFFER, $again['offer']);
    }

    public function testExpiredCanceledSubscriptionIsResumedByCheckout(): void
    {
        $clock = $this->freezeClock();
        $id = self::idOf($this->paidSession(true));
        $this->send('POST', "/api/sessions/$id/subscription/cancel");
        $clock->advance('+8 days');

        $resumed = $this->decode($this->checkout($id));
        $subscription = self::arrAt($resumed, 'subscription');
        self::assertSame('active', $subscription['status']);
        self::assertTrue(self::boolAt($resumed, 'access'));
        self::assertCount(2, $this->paymentRows($id));
        self::assertSame([2900, 39900], array_column($this->paymentRows($id), 'amount'));
    }

    public function testSubscriptionDoesNotGiveAccessToAnotherProfile(): void
    {
        $this->freezeClock();
        $this->paidSession(true);

        $this->newBrowser();  // другой человек — другая cookie профиля
        $stranger = self::idOf($this->finishedSession(true));
        $state = $this->decode($this->send('GET', "/api/sessions/$stranger"));
        self::assertFalse(self::boolAt($state, 'access'));
        self::assertNull($state['subscription']);
        $this->assertError($this->send('GET', "/api/sessions/$stranger/result"), 402, 'Результат доступен по подписке');
    }
}
