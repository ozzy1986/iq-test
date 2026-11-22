<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

/** POST /api/sessions/{id}/checkout: валидация почты, списание, отказ банка, повтор. */
final class CheckoutTest extends ApiTestCase
{
    public function testCheckoutOnUnknownSessionIs404(): void
    {
        $this->assertError(
            $this->checkout('00000000-0000-4000-8000-000000000000'),
            404,
            'Тест не найден',
        );
    }

    public function testInvalidEmailIs422AndNothingIsCharged(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $this->assertError($this->checkout($id, 'not-an-email'), 422, 'Проверьте адрес почты');
        $this->assertError($this->checkout($id, str_repeat('a', 250) . '@b.ru'), 422, 'Проверьте адрес почты');
        self::assertSame([], $this->paymentRows($id));
    }

    public function testEmailIsRejectedBeforeCheckingSessionStatus(): void
    {
        $id = self::idOf($this->createSession());
        $this->assertError($this->checkout($id, 'bad'), 422, 'Проверьте адрес почты');
    }

    public function testCheckoutBeforeFinishIs409AndChargesNothing(): void
    {
        $id = self::idOf($this->createSession());
        $this->assertError($this->checkout($id), 409, 'Сначала завершите тест');
        self::assertSame([], $this->paymentRows($id));
    }

    public function testFirstCheckoutChargesTrialAndCreatesSubscription(): void
    {
        $finished = $this->finishedSession(true);
        $id = self::idOf($finished);

        $paid = $this->decode($this->checkout($id));
        self::assertTrue(self::boolAt($paid, 'access'));
        $subscription = self::arrAt($paid, 'subscription');
        self::assertTrue($subscription['trial']);
        self::assertSame('monthly', $subscription['plan']);
        self::assertSame('active', $subscription['status']);
        self::assertTrue($subscription['active']);

        $rows = $this->paymentRows($id);
        self::assertCount(1, $rows);
        self::assertSame(2900, $rows[0]['amount']);
        self::assertSame('RUB', $rows[0]['currency']);
        self::assertSame('mock', $rows[0]['provider']);
        self::assertSame('succeeded', $rows[0]['status']);
        self::assertSame(1, $this->eventCount('payment_success', $id));
    }

    public function testCheckoutSavesNormalisedEmailOnTheSession(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $paid = $this->decode($this->checkout($id, ' Buyer@Example.COM '));
        self::assertSame('buyer@example.com', $paid['email']);
        self::assertSame('buyer@example.com', $this->state($id)['email']);
    }

    public function testRepeatedCheckoutDoesNotAddAPaymentRow(): void
    {
        $id = self::idOf($this->paidSession(true));

        self::assertSame(200, $this->checkout($id)->status);
        self::assertSame(200, $this->checkout($id)->status);

        self::assertCount(1, $this->paymentRows($id));
        self::assertSame(1, $this->eventCount('payment_success', $id));
    }

    public function testDeclinedPaymentIs402AndKeepsPaywallAndRecordsFailedAttempt(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $this->payWith(false);

        $this->assertError($this->checkout($id), 402, 'Платёж не прошёл. Попробуйте ещё раз.');

        $rows = $this->paymentRows($id);
        self::assertCount(1, $rows);
        self::assertSame('failed', $rows[0]['status']);
        self::assertSame(2900, $rows[0]['amount']);

        $state = $this->state($id);
        self::assertFalse(self::boolAt($state, 'access'));
        self::assertNull($state['subscription']);
        self::assertNull($state['email'], 'неудачная оплата почту не сохраняет');
        self::assertSame(0, $this->eventCount('payment_success', $id));
        self::assertSame(402, $this->send('GET', "/api/sessions/$id/result")->status);
    }

    public function testRetryAfterDeclinedPaymentSucceedsAndKeepsBothAttempts(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $this->payWith(false);
        self::assertSame(402, $this->checkout($id)->status);

        $this->payWith(true);
        $paid = $this->decode($this->checkout($id));
        self::assertTrue(self::boolAt($paid, 'access'));

        $statuses = array_column($this->paymentRows($id), 'status');
        self::assertSame(['failed', 'succeeded'], $statuses);
    }
}
