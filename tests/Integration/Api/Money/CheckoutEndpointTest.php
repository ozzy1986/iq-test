<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api\Money;

use Iq\Billing\AccessPolicy;
use Iq\Billing\Billing;
use Iq\Billing\PaymentListener;
use Iq\Billing\PaymentRepository;
use Iq\Billing\SubscriptionRepository;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Uuid;
use Iq\Tests\Integration\Billing\Fixtures;

/** POST /api/sessions/{id}/checkout на прохождениях, положенных прямо в базу. */
final class CheckoutEndpointTest extends MoneyTestCase
{
    public function testUnknownOrMalformedSessionIs404(): void
    {
        $this->assertError($this->checkout(Uuid::v4()), 404, 'Тест не найден');
        $this->assertError($this->checkout('not-a-uuid'), 404, 'Тест не найден');
        self::assertSame([], $this->provider->calls);
    }

    public function testBadEmailIs422EvenForUnknownSession(): void
    {
        $this->assertError($this->checkout(Uuid::v4(), 'bad'), 422, 'Проверьте адрес почты');
    }

    public function testMissingOrNonStringEmailIs422(): void
    {
        $id = $this->finishedInDb();
        $this->assertError($this->send('POST', "/api/sessions/$id/checkout"), 422, 'Проверьте адрес почты');
        $this->assertError($this->send('POST', "/api/sessions/$id/checkout", ['email' => 5]), 422, 'Проверьте адрес почты');
        self::assertSame([], $this->paymentRows($id));
    }

    public function testInvalidEmailOnFinishedSessionChargesNothing(): void
    {
        $id = $this->finishedInDb();
        $this->assertError($this->checkout($id, str_repeat('a', 250) . '@b.ru'), 422, 'Проверьте адрес почты');
        self::assertSame([], $this->provider->calls);
        self::assertSame([], $this->paymentRows($id));
    }

    public function testUnfinishedSessionIs409AndReleasesTheProfileLock(): void
    {
        $id = $this->startedInDb();
        $this->assertError($this->checkout($id), 409, 'Сначала завершите тест');
        self::assertSame([], $this->provider->calls);
        self::assertSame([], $this->paymentRows($id));

        $other = Fixtures::secondConnection($this->app);
        $free = $other->one('SELECT IS_FREE_LOCK(?) AS f', [$this->app->get(Billing::class)->profileLock($this->profileOf($id))]);
        self::assertSame(1, $free['f'] ?? null, 'блокировка профиля отпущена');
    }

    public function testFirstCheckoutChargesTrialFromThePlanAndReturnsState(): void
    {
        $id = $this->finishedInDb();
        $profile = $this->profileOf($id);

        $res = $this->checkout($id, ' Buyer@Example.COM ');
        self::assertSame(200, $res->status);
        $state = $this->decode($res);

        self::assertSame($id, $state['id']);
        self::assertArrayNotHasKey('profile_id', $state);
        self::assertSame('finished', $state['status']);
        self::assertTrue(self::boolAt($state, 'access'));
        self::assertSame('buyer@example.com', $state['email']);
        $sub = self::arrAt($state, 'subscription');
        self::assertSame('active', $sub['status']);
        self::assertTrue($sub['trial']);
        self::assertTrue($sub['active']);
        self::assertArrayHasKey('preview', $state);

        self::assertCount(1, $this->provider->calls);
        $call = $this->provider->calls[0];
        self::assertSame(2900, $call['amount']);
        self::assertSame('RUB', $call['currency']);
        self::assertSame('buyer@example.com', $call['email']);
        self::assertSame($id, $call['reference']);
        self::assertMatchesRegularExpression(self::UUID_V4, $call['key']);

        $rows = $this->paymentRows($id);
        self::assertCount(1, $rows);
        self::assertSame('succeeded', $rows[0]['status']);
        self::assertSame(2900, $rows[0]['amount']);
        self::assertSame($profile, $rows[0]['profile_id']);
        self::assertSame('buyer@example.com', $this->storedEmail($id));
        self::assertSame(1, $this->eventCount('payment_success', $id));
        self::assertSame(1, $this->subscriptionCount($profile));
    }

    public function testAmountFromTheClientIsIgnored(): void
    {
        $id = $this->finishedInDb();
        $res = $this->send('POST', "/api/sessions/$id/checkout", [
            'email' => 'buyer@example.com',
            'amount' => 1,
            'offer' => ['trial' => true, 'amount' => 1, 'days' => 365],
        ]);
        self::assertSame(200, $res->status);
        self::assertSame(2900, $this->provider->calls[0]['amount']);
        self::assertSame([2900], array_column($this->paymentRows($id), 'amount'));
    }

    public function testRepeatedCheckoutChargesOnceAndKeepsTheFirstEmail(): void
    {
        $id = $this->finishedInDb();
        self::assertSame(200, $this->checkout($id, 'first@example.com')->status);

        $again = $this->checkout($id, 'second@example.com');
        self::assertSame(200, $again->status);
        self::assertTrue(self::boolAt($this->decode($again), 'access'));
        self::assertSame('first@example.com', $this->decode($again)['email']);

        self::assertCount(1, $this->provider->calls);
        self::assertCount(1, $this->paymentRows($id));
        self::assertSame(1, $this->eventCount('payment_success', $id));
    }

    public function testAnotherSessionOfAPaidProfileIsNotChargedAgain(): void
    {
        $profile = Uuid::v4();
        $first = $this->finishedInDb($profile);
        $second = $this->finishedInDb($profile);
        self::assertSame(200, $this->checkout($first)->status);

        $state = $this->decode($this->checkout($second));
        self::assertTrue(self::boolAt($state, 'access'));
        self::assertCount(1, $this->provider->calls);
        self::assertSame([], $this->paymentRows($second));
        self::assertSame(1, $this->subscriptionCount($profile));
    }

    public function testDeclineIs402RecordsTheAttemptAndChangesNothingElse(): void
    {
        $id = $this->finishedInDb();
        $profile = $this->profileOf($id);
        $this->provider->succeed = false;

        $this->assertError($this->checkout($id), 402, 'Платёж не прошёл. Попробуйте ещё раз.');

        $rows = $this->paymentRows($id);
        self::assertCount(1, $rows);
        self::assertSame('failed', $rows[0]['status']);
        self::assertSame(2900, $rows[0]['amount']);
        self::assertNull($this->storedEmail($id));
        self::assertSame(0, $this->eventCount('payment_success', $id));
        self::assertSame(0, $this->subscriptionCount($profile));
    }

    public function testRetryAfterDeclineUsesANewIdempotencyKeyAndSucceeds(): void
    {
        $id = $this->finishedInDb();
        $this->provider->succeed = false;
        self::assertSame(402, $this->checkout($id)->status);
        $this->provider->succeed = true;

        $state = $this->decode($this->checkout($id));
        self::assertTrue(self::boolAt($state, 'access'));
        self::assertSame(['failed', 'succeeded'], array_column($this->paymentRows($id), 'status'));
        self::assertCount(2, $this->provider->calls);
        self::assertNotSame($this->provider->calls[0]['key'], $this->provider->calls[1]['key']);
    }

    /** Тест в ApiTestCase меняет провайдера между запросами (payWith): подмена должна действовать. */
    public function testProviderReplacedBetweenRequestsIsUsed(): void
    {
        $id = $this->finishedInDb();
        $this->payWith(false);
        self::assertSame(402, $this->checkout($id)->status);
        $this->payWith(true);
        self::assertSame(200, $this->checkout($id)->status);
    }

    /**
     * Провайдер недоступен: 500, но попытка уже записана (pending) — подписки, почты и события нет.
     * Повтор проводит её с тем же ключом и той же суммой.
     */
    public function testProviderDownLeavesOnlyAPendingAttemptAndRetryCompletesIt(): void
    {
        $id = $this->finishedInDb();
        $profile = $this->profileOf($id);
        $this->provider->failBeforeNextCharge = true;

        $this->assertError($this->checkout($id), 500, 'Внутренняя ошибка. Попробуйте ещё раз.');
        $rows = $this->paymentRows($id);
        self::assertSame(['pending'], array_column($rows, 'status'));
        self::assertSame([2900], array_column($rows, 'amount'));
        self::assertSame(0, $this->subscriptionCount($profile));
        self::assertNull($this->storedEmail($id));
        self::assertSame(0, $this->eventCount('payment_success', $id));

        self::assertSame(200, $this->checkout($id)->status);
        self::assertCount(1, $this->provider->calls);
        self::assertSame(array_column($rows, 'idempotency_key'), [$this->provider->calls[0]['key']]);
        self::assertSame(['succeeded'], array_column($this->paymentRows($id), 'status'));
        self::assertSame(1, $this->eventCount('payment_success', $id));
    }

    /**
     * Ответ провайдера потерян (таймаут): деньги, возможно, уже списаны. Платёж записан до списания
     * (pending), поэтому повтор не списывает заново, а спрашивает у провайдера исход по ключу и доводит его.
     */
    public function testRetryAfterLostProviderAnswerSettlesWithoutSecondCharge(): void
    {
        $id = $this->finishedInDb();
        $this->provider->loseNextAnswer = true;
        $this->assertError($this->checkout($id), 500, 'Внутренняя ошибка. Попробуйте ещё раз.');
        self::assertSame(['pending'], array_column($this->paymentRows($id), 'status'));

        $state = $this->decode($this->checkout($id));
        self::assertTrue(self::boolAt($state, 'access'));
        self::assertSame('buyer@example.com', $state['email']);
        self::assertCount(1, $this->provider->calls, 'второго списания нет');
        self::assertSame([$this->provider->calls[0]['key']], $this->provider->statusCalls);
        self::assertSame([$this->provider->calls[0]['key']], array_column($this->paymentRows($id), 'idempotency_key'));
        self::assertSame(['succeeded'], array_column($this->paymentRows($id), 'status'));
        self::assertSame(1, $this->eventCount('payment_success', $id));
    }

    /** Блокировку профиля держит параллельная оплата дольше, чем мы готовы ждать: 503 с Retry-After, без списания. */
    public function testProfileLockTimeoutIs503WithRetryAfter(): void
    {
        $id = $this->finishedInDb();
        $c = $this->app;
        $c->instance(Billing::class, new Billing(
            $c->get(Database::class),
            $c->get(SubscriptionRepository::class),
            $c->get(PaymentRepository::class),
            $c->get(AccessPolicy::class),
            $this->provider,
            $c->get(Clock::class),
            $c->get(PaymentListener::class),
            lockTimeoutSec: 1,
        ));
        $other = Fixtures::secondConnection($c);
        $lock = $c->get(Billing::class)->profileLock($this->profileOf($id));
        self::assertSame(1, $other->one('SELECT GET_LOCK(?, 0) AS got', [$lock])['got'] ?? null);

        $res = $this->checkout($id);
        $this->assertError($res, 503, 'Платёж уже обрабатывается. Попробуйте через минуту.');
        self::assertSame('10', self::header($res, 'Retry-After'));
        self::assertSame([], $this->provider->calls);
        self::assertSame([], $this->paymentRows($id));

        $other->run('SELECT RELEASE_LOCK(?)', [$lock]);
        self::assertSame(200, $this->checkout($id)->status);
    }

    /**
     * Один пробный на почту: новая cookie (новый профиль) с той же почтой видит в SessionState пробный,
     * но заплатить 29 ₽ ещё раз нельзя. Молча списать 399 ₽ тоже нельзя — 409 с новой ценой, без списания;
     * подтверждение — тот же запрос с expected_amount = новой цене.
     */
    public function testSecondTrialForTheSameEmailIs409WithTheFullPriceOffer(): void
    {
        self::assertSame(200, $this->checkout($this->finishedInDb(), 'Same@Example.com')->status);

        $id = $this->finishedInDb();   // другой браузер — другой профиль
        self::assertSame(self::TRIAL_OFFER, $this->state($id)['offer'], 'о почте SessionState ещё не знает');

        $res = $this->checkout($id, 'same@example.com');
        self::assertSame(409, $res->status);
        self::assertSame(['detail' => 'Цена изменилась', 'offer' => self::FULL_OFFER], $this->decode($res));
        $res = $this->send('POST', "/api/sessions/$id/checkout", ['email' => 'same@example.com', 'expected_amount' => 2900]);
        self::assertSame(['detail' => 'Цена изменилась', 'offer' => self::FULL_OFFER], $this->decode($res));
        self::assertCount(1, $this->provider->calls);
        self::assertSame([], $this->paymentRows($id));
        self::assertSame(0, $this->subscriptionCount($this->profileOf($id)));

        $res = $this->send('POST', "/api/sessions/$id/checkout", ['email' => 'same@example.com', 'expected_amount' => 39900]);
        self::assertSame(200, $res->status);
        $sub = self::arrAt($this->decode($res), 'subscription');
        self::assertFalse($sub['trial']);
        self::assertSame([2900, 39900], array_column($this->provider->calls, 'amount'));
        self::assertSame([39900], array_column($this->paymentRows($id), 'amount'));
    }

    public function testExpectedAmountEqualToTheOfferCharges(): void
    {
        $id = $this->finishedInDb();
        $res = $this->send('POST', "/api/sessions/$id/checkout", ['email' => 'buyer@example.com', 'expected_amount' => 2900]);
        self::assertSame(200, $res->status);
        self::assertSame([2900], array_column($this->paymentRows($id), 'amount'));
    }

    public function testExpectedAmountDifferentFromTheOfferIs409(): void
    {
        $id = $this->finishedInDb();
        $res = $this->send('POST', "/api/sessions/$id/checkout", ['email' => 'buyer@example.com', 'expected_amount' => 39900]);
        self::assertSame(409, $res->status);
        self::assertSame(['detail' => 'Цена изменилась', 'offer' => self::TRIAL_OFFER], $this->decode($res));
        self::assertSame([], $this->provider->calls);
    }

    public function testMalformedExpectedAmountIs422(): void
    {
        $id = $this->finishedInDb();
        foreach (['2900', 29.5, 0, -1, true, 10_000_001] as $bad) {
            $res = $this->send('POST', "/api/sessions/$id/checkout", ['email' => 'buyer@example.com', 'expected_amount' => $bad]);
            $this->assertError($res, 422, 'Поле expected_amount: ожидалось целое от 1 до 10000000');
        }
        self::assertSame(200, $this->send('POST', "/api/sessions/$id/checkout", ['email' => 'buyer@example.com', 'expected_amount' => null])->status);
    }

    /** Повторный клик, когда доступ уже есть, — 200 без списания, даже если expected_amount устарел. */
    public function testExpectedAmountIsIgnoredWhenAccessAlreadyExists(): void
    {
        $id = $this->finishedInDb();
        self::assertSame(200, $this->checkout($id)->status);
        $res = $this->send('POST', "/api/sessions/$id/checkout", ['email' => 'buyer@example.com', 'expected_amount' => 39900]);
        self::assertSame(200, $res->status);
        self::assertCount(1, $this->provider->calls);
    }

    /** Продление после пробного периода — новая попытка оплаты, ключ не совпадает с первой оплатой. */
    public function testRenewalUsesANewIdempotencyKey(): void
    {
        $clock = $this->freezeClock();
        $profile = Uuid::v4();
        self::assertSame(200, $this->checkout($this->finishedInDb($profile))->status);
        $clock->advance('+8 days');
        self::assertSame(200, $this->checkout($this->finishedInDb($profile))->status);
        self::assertCount(2, $this->provider->calls);
        self::assertNotSame($this->provider->calls[0]['key'], $this->provider->calls[1]['key']);
    }

    public function testReturningProfileWithExpiredTrialPaysFullPrice(): void
    {
        $clock = $this->freezeClock();
        $profile = Uuid::v4();
        $first = $this->finishedInDb($profile);
        self::assertSame(200, $this->checkout($first)->status);
        $clock->advance('+8 days');

        $second = $this->finishedInDb($profile);
        $state = $this->decode($this->checkout($second));
        $sub = self::arrAt($state, 'subscription');
        self::assertFalse($sub['trial']);
        self::assertSame('2026-11-30T12:00:00+00:00', $sub['started_at']);
        self::assertSame('2026-12-30T12:00:00+00:00', $sub['current_period_end']);
        self::assertSame([39900], array_column($this->paymentRows($second), 'amount'));
    }

    public function testCheckoutIsRateLimitedTo10PerMinute(): void
    {
        $id = $this->finishedInDb();
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(200, $this->checkout($id)->status, "запрос $i");
        }
        self::assertSame(429, $this->checkout($id)->status);
        self::assertCount(1, $this->provider->calls);
    }
}
