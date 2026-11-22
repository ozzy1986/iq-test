<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api\Money;

use Iq\Infra\Uuid;

/** POST /api/sessions/{id}/subscription/cancel на прохождениях, положенных прямо в базу. */
final class CancelEndpointTest extends MoneyTestCase
{
    public function testUnknownSessionIs404(): void
    {
        $this->assertError($this->cancel(Uuid::v4()), 404, 'Тест не найден');
        $this->assertError($this->cancel('nope'), 404, 'Тест не найден');
    }

    public function testNoSubscriptionIs404(): void
    {
        $id = $this->finishedInDb();
        $this->assertError($this->cancel($id), 404, 'Подписки нет');
        self::assertSame(0, $this->eventCount('subscription_cancel'));
    }

    public function testCancelKeepsAccessUntilPeriodEndAndIsIdempotent(): void
    {
        $clock = $this->freezeClock();
        $id = $this->finishedInDb();
        self::assertSame(200, $this->checkout($id)->status);
        $clock->advance('+1 day');

        $first = $this->cancel($id);
        self::assertSame(200, $first->status);
        $state = $this->decode($first);
        self::assertSame($id, $state['id']);
        $sub = self::arrAt($state, 'subscription');
        self::assertSame('canceled', $sub['status']);
        self::assertTrue($sub['active']);
        self::assertSame('2026-11-29T12:00:00+00:00', $sub['current_period_end']);
        self::assertTrue(self::boolAt($state, 'access'));

        $row = $this->db()->one('SELECT canceled_at FROM subscriptions WHERE profile_id = ?', [$this->profileOf($id)]);
        self::assertNotNull($row);
        self::assertStringStartsWith('2026-11-23 12:00:00', self::strAt($row, 'canceled_at'));

        $clock->advance('+1 hour');
        $second = $this->cancel($id);
        self::assertSame(200, $second->status);
        self::assertSame('canceled', self::arrAt($this->decode($second), 'subscription')['status']);
        self::assertSame(1, $this->eventCount('subscription_cancel', $id));
        $row = $this->db()->one('SELECT canceled_at FROM subscriptions WHERE profile_id = ?', [$this->profileOf($id)]);
        self::assertNotNull($row);
        self::assertStringStartsWith('2026-11-23 12:00:00', self::strAt($row, 'canceled_at'), 'повтор не сдвигает время отмены');
    }

    public function testCancelFromAnotherSessionOfTheSameProfile(): void
    {
        $profile = Uuid::v4();
        $paid = $this->finishedInDb($profile);
        $other = $this->startedInDb($profile);
        self::assertSame(200, $this->checkout($paid)->status);

        $state = $this->decode($this->cancel($other));
        self::assertSame($other, $state['id']);
        self::assertSame('canceled', self::arrAt($state, 'subscription')['status']);
        self::assertSame(1, $this->eventCount('subscription_cancel', $other));
    }

    public function testExpiredCanceledSubscriptionIsResumedAtFullPrice(): void
    {
        $clock = $this->freezeClock();
        $id = $this->finishedInDb();
        self::assertSame(200, $this->checkout($id)->status);
        self::assertSame(200, $this->cancel($id)->status);
        $clock->advance('+8 days');

        $state = $this->decode($this->checkout($id));
        self::assertSame('active', self::arrAt($state, 'subscription')['status']);
        self::assertTrue(self::boolAt($state, 'access'));
        self::assertSame([2900, 39900], array_column($this->paymentRows($id), 'amount'));
    }
}
