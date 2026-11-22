<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

use Iq\Billing\AccessPolicy;
use Iq\Billing\Billing;
use Iq\Billing\PaymentProvider;
use Iq\Billing\PaymentRepository;
use Iq\Billing\PaymentStatus;
use Iq\Billing\Plan;
use Iq\Billing\Subscription;
use Iq\Billing\SubscriptionRepository;
use Iq\Billing\SubscriptionStatus;
use Iq\Container;
use Iq\Http\HttpError;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Uuid;
use Iq\Tests\FrozenClock;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

final class BillingTest extends TestCase
{
    private const string EMAIL = 'anna@example.ru';

    private Container $app;
    private Database $db;
    private FrozenClock $clock;
    private ScriptedProvider $provider;
    private Billing $billing;
    private string $profile;
    private string $session;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->clock = new FrozenClock('2026-11-22 18:00:00.250');
        $this->provider = new ScriptedProvider();
        $this->app->instance(Clock::class, $this->clock);
        $this->app->instance(PaymentProvider::class, $this->provider);
        $this->db = $this->app->get(Database::class);
        $this->billing = $this->app->get(Billing::class);
        $this->profile = Uuid::v4();
        $this->session = Fixtures::finishedSession($this->db, $this->profile);
    }

    private function checkout(?string $key = null): \Iq\Billing\CheckoutResult
    {
        return $this->billing->checkout($this->session, $this->profile, self::EMAIL, $key ?? Uuid::v4());
    }

    /** @return list<array<string, mixed>> */
    private function payments(): array
    {
        return $this->db->all('SELECT amount, currency, provider, provider_payment_id, status, session_id, idempotency_key FROM payments WHERE profile_id = ? ORDER BY id', [$this->profile]);
    }

    private function subscription(): ?Subscription
    {
        return $this->app->get(SubscriptionRepository::class)->findByProfile($this->profile);
    }

    public function testFirstCheckoutChargesTrialPriceFromPlanAndActivates(): void
    {
        $key = Uuid::v4();
        $result = $this->checkout($key);

        self::assertTrue($result->charged);
        self::assertSame(['trial' => true, 'amount' => 2900, 'days' => 7], $result->offer?->toArray());
        self::assertSame([['amount' => Plan::TRIAL_AMOUNT, 'currency' => 'RUB', 'email' => self::EMAIL, 'reference' => $this->session, 'key' => $key]], $this->provider->calls);
        self::assertSame([[
            'amount' => 2900, 'currency' => 'RUB', 'provider' => 'scripted', 'provider_payment_id' => 'sp-1',
            'status' => 'succeeded', 'session_id' => $this->session, 'idempotency_key' => $key,
        ]], $this->payments());

        $sub = $this->subscription();
        self::assertNotNull($sub);
        self::assertEquals($sub, $result->subscription);
        self::assertSame(SubscriptionStatus::Active, $sub->status);
        self::assertEquals($this->clock->now(), $sub->startedAt);
        self::assertEquals($this->clock->now()->modify('+7 days'), $sub->currentPeriodEnd);
        self::assertTrue($sub->isTrial());
        self::assertTrue($this->app->get(AccessPolicy::class)->hasAccess($sub));
    }

    public function testCheckoutTakesNoAmountFromOutside(): void
    {
        $params = array_map(static fn (\ReflectionParameter $p) => $p->getName(), new \ReflectionMethod(Billing::class, 'checkout')->getParameters());
        self::assertSame(['sessionId', 'profileId', 'email', 'idempotencyKey', 'beforeCharge', 'afterPaid'], $params);
    }

    public function testRepeatCheckoutIsExactlyOnePayment(): void
    {
        $key = Uuid::v4();
        $this->checkout($key);
        $again = $this->checkout();           // повторный клик — новый ключ
        $sameKey = $this->checkout($key);     // повтор того же запроса

        self::assertFalse($again->charged);
        self::assertNull($again->offer);
        self::assertFalse($sameKey->charged);
        self::assertCount(1, $this->provider->calls);
        self::assertCount(1, $this->payments());
        self::assertSame(1, Fixtures::count($this->db, 'subscriptions', $this->profile));
    }

    public function testFailedChargeIsRecordedThen402AndNoSubscription(): void
    {
        $this->provider->succeed = false;
        $key = Uuid::v4();
        try {
            $this->checkout($key);
            self::fail('ожидали 402');
        } catch (HttpError $e) {
            self::assertSame(402, $e->status);
            self::assertSame('Платёж не прошёл. Попробуйте ещё раз.', $e->detail);
        }
        self::assertFalse($this->db->pdo()->inTransaction(), 'запись о неудаче должна быть зафиксирована');
        self::assertSame([[
            'amount' => 2900, 'currency' => 'RUB', 'provider' => 'scripted', 'provider_payment_id' => null,
            'status' => 'failed', 'session_id' => $this->session, 'idempotency_key' => $key,
        ]], $this->payments());
        self::assertNull($this->subscription());

        // Тот же ключ — тот же ответ, без нового списания.
        try {
            $this->checkout($key);
            self::fail('ожидали 402');
        } catch (HttpError $e) {
            self::assertSame(402, $e->status);
        }
        self::assertCount(1, $this->provider->calls);

        // Новая попытка: подписки так и не было, значит, всё ещё пробный период.
        $this->provider->succeed = true;
        $result = $this->checkout();
        self::assertTrue($result->charged);
        self::assertSame([2900, 2900], array_column($this->provider->calls, 'amount'));
        self::assertSame(['failed', 'succeeded'], array_column($this->payments(), 'status'));
    }

    public function testRenewalOfExpiredSubscriptionChargesFullPrice(): void
    {
        $first = $this->checkout()->subscription;
        $this->clock->advance('+7 days');     // ровно конец периода — доступа уже нет

        $result = $this->checkout();

        self::assertTrue($result->charged);
        self::assertSame(['trial' => false, 'amount' => 39900, 'days' => 30], $result->offer?->toArray());
        self::assertSame([Plan::TRIAL_AMOUNT, Plan::AMOUNT], array_column($this->provider->calls, 'amount'));
        self::assertSame([2900, 39900], array_column($this->payments(), 'amount'));
        self::assertSame($first->id, $result->subscription->id);
        self::assertEquals($this->clock->now(), $result->subscription->startedAt);
        self::assertEquals($this->clock->now()->modify('+30 days'), $result->subscription->currentPeriodEnd);
        self::assertFalse($result->subscription->isTrial());
    }

    public function testCanceledButPaidSubscriptionIsNotChargedAgain(): void
    {
        $this->checkout();
        $this->billing->cancel($this->profile);
        $result = $this->checkout();
        self::assertFalse($result->charged);
        self::assertSame(SubscriptionStatus::Canceled, $result->subscription->status);
        self::assertCount(1, $this->provider->calls);
    }

    public function testCancelIsIdempotentAndKeepsAccessUntilPeriodEnd(): void
    {
        self::assertNull($this->billing->cancel($this->profile), 'подписки нет');

        $this->checkout();
        $calls = 0;
        $onCanceled = function (Subscription $s) use (&$calls): void {
            $calls++;
            self::assertTrue($this->db->pdo()->inTransaction());
        };
        $this->clock->advance('+1 day');
        $canceled = $this->billing->cancel($this->profile, $onCanceled);
        $this->clock->advance('+1 hour');
        $again = $this->billing->cancel($this->profile, $onCanceled);

        self::assertSame(1, $calls, 'событие отмены — только при настоящей смене статуса');
        self::assertNotNull($canceled);
        self::assertEquals($canceled, $again);
        self::assertSame(SubscriptionStatus::Canceled, $canceled->status);
        self::assertEquals($this->clock->now()->modify('-1 hour'), $canceled->canceledAt);

        $policy = $this->app->get(AccessPolicy::class);
        self::assertTrue($policy->hasAccess($canceled));
        $this->clock->advance('+5 days +22 hours');
        self::assertTrue($policy->hasAccess($canceled));
        $this->clock->advance('+1 hour');
        self::assertFalse($policy->hasAccess($canceled));
    }

    public function testHooksRunInsideTheTransaction(): void
    {
        $log = [];
        $result = $this->billing->checkout(
            $this->session,
            $this->profile,
            self::EMAIL,
            Uuid::v4(),
            beforeCharge: function () use (&$log): void {
                $log[] = 'before:' . count($this->provider->calls) . ':' . var_export($this->db->pdo()->inTransaction(), true);
            },
            afterPaid: function (Subscription $s) use (&$log): void {
                $log[] = 'after:' . $s->status->value . ':' . var_export($this->db->pdo()->inTransaction(), true);
            },
        );
        self::assertTrue($result->charged);
        self::assertSame(['before:0:true', 'after:active:true'], $log);
    }

    public function testBeforeChargeCanRefuseWithoutCharging(): void
    {
        try {
            $this->billing->checkout($this->session, $this->profile, self::EMAIL, Uuid::v4(), beforeCharge: static function (): void {
                throw HttpError::conflict('Сначала завершите тест');
            });
            self::fail('ожидали 409');
        } catch (HttpError $e) {
            self::assertSame(409, $e->status);
        }
        self::assertSame([], $this->provider->calls);
        self::assertSame([], $this->payments());
        self::assertNull($this->subscription());
    }

    public function testRefusesToRunInsideSomeoneElsesTransaction(): void
    {
        // Иначе запись о неудачном платеже откатилась бы вместе с чужой транзакцией.
        try {
            $this->db->transaction(fn () => $this->checkout());
            self::fail('ожидали LogicException');
        } catch (\LogicException) {
        }
        self::assertSame([], $this->provider->calls);
        self::assertSame([], $this->payments());
    }

    public function testRejectsMalformedOrForeignIdempotencyKey(): void
    {
        try {
            $this->checkout('repeat-me');
            self::fail('ключ не UUID');
        } catch (\InvalidArgumentException) {
        }

        $key = Uuid::v4();
        $this->checkout($key);
        $stranger = Uuid::v4();
        $this->expectException(\DomainException::class);
        $this->billing->checkout(Fixtures::finishedSession($this->db, $stranger), $stranger, self::EMAIL, $key);
    }

    /**
     * Первая оплата профиля, у которого ещё нет строки подписки: блокировать нечего, поэтому
     * параллельный запрос держит именованную блокировку профиля. Пока она занята, второй запрос ждёт
     * и ничего не списывает; после фиксации первого — видит активную подписку.
     */
    public function testSecondConnectionWaitsForTheFirstPayment(): void
    {
        $other = Fixtures::secondConnection($this->app);
        self::assertSame(1, $other->one('SELECT GET_LOCK(?, 0) AS got', [Billing::lockName($this->profile)])['got'] ?? null);
        $other->pdo()->beginTransaction();
        $otherKey = Uuid::v4();
        new PaymentRepository($other)->record($this->session, $this->profile, Plan::TRIAL_AMOUNT, Plan::CURRENCY, 'scripted', 'sp-other', $otherKey, PaymentStatus::Succeeded, $this->clock->now());
        new SubscriptionRepository($other)->activate($this->profile, \Iq\Billing\Offer::for(null), $this->clock->now());

        $impatient = new Billing(
            $this->db,
            $this->app->get(SubscriptionRepository::class),
            $this->app->get(PaymentRepository::class),
            $this->app->get(AccessPolicy::class),
            $this->provider,
            $this->clock,
            lockTimeoutSec: 1,
        );
        $started = microtime(true);
        try {
            $impatient->checkout($this->session, $this->profile, self::EMAIL, Uuid::v4());
            self::fail('пока первый платёж не завершён, второй не должен пройти');
        } catch (\RuntimeException $e) {
            self::assertNotInstanceOf(HttpError::class, $e);
            $waited = microtime(true) - $started;
            self::assertGreaterThanOrEqual(0.9, $waited, 'второй запрос должен был ждать');
            self::assertLessThan(5.0, $waited, 'ждать должен именованную блокировку, а не строку подписки');
            self::assertStringContainsString('блокировку оплаты', $e->getMessage());
        }
        self::assertSame([], $this->provider->calls);
        self::assertFalse($this->db->pdo()->inTransaction());

        $other->pdo()->commit();
        $other->run('SELECT RELEASE_LOCK(?)', [Billing::lockName($this->profile)]);

        $result = $impatient->checkout($this->session, $this->profile, self::EMAIL, Uuid::v4());
        self::assertFalse($result->charged);
        self::assertSame([], $this->provider->calls);
        self::assertSame(['succeeded'], array_column($this->payments(), 'status'));
    }

    public function testLockIsReleasedAfterCheckoutAndAfterFailure(): void
    {
        $other = Fixtures::secondConnection($this->app);
        $this->provider->succeed = false;
        try {
            $this->checkout();
        } catch (HttpError) {
        }
        self::assertSame(1, $other->one('SELECT IS_FREE_LOCK(?) AS free', [Billing::lockName($this->profile)])['free'] ?? null);
        $this->provider->succeed = true;
        $this->checkout();
        self::assertSame(1, $other->one('SELECT IS_FREE_LOCK(?) AS free', [Billing::lockName($this->profile)])['free'] ?? null);
    }
}
