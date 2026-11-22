<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

use Iq\Billing\AccessPolicy;
use Iq\Billing\Billing;
use Iq\Billing\Charge;
use Iq\Billing\PaymentListener;
use Iq\Billing\PaymentProvider;
use Iq\Billing\PaymentRepository;
use Iq\Billing\PaymentStatus;
use Iq\Billing\Plan;
use Iq\Billing\PriceChanged;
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

    /** Billing с другим провайдером, слушателем или временем ожидания блокировки — прочее из контейнера. */
    private function billingWith(?PaymentProvider $provider = null, ?PaymentListener $listener = null, int $lockTimeoutSec = 10): Billing
    {
        return new Billing(
            $this->db,
            $this->app->get(SubscriptionRepository::class),
            $this->app->get(PaymentRepository::class),
            $this->app->get(AccessPolicy::class),
            $provider ?? $this->provider,
            $this->clock,
            $listener ?? $this->app->get(PaymentListener::class),
            lockTimeoutSec: $lockTimeoutSec,
        );
    }

    private function eventCount(string $name): int
    {
        $row = $this->db->one('SELECT COUNT(*) AS n FROM events WHERE name = ? AND session_id = ?', [$name, $this->session]);
        return is_int($row['n'] ?? null) ? $row['n'] : -1;
    }

    private function sessionEmail(): mixed
    {
        return $this->db->one('SELECT email FROM test_sessions WHERE id = ?', [$this->session])['email'] ?? null;
    }

    /** Оплата, которая падает исключением (не HttpError): потерянный ответ, недоступный провайдер. */
    private function crashingCheckout(): void
    {
        try {
            $this->checkout();
            self::fail('ожидали исключение');
        } catch (HttpError $e) {
            throw $e;
        } catch (\RuntimeException) {
        }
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
        // expectedAmount — не источник суммы, а проверка: не совпала с тарифом — PriceChanged, без списания.
        self::assertSame(['sessionId', 'profileId', 'email', 'idempotencyKey', 'beforeCharge', 'expectedAmount'], $params);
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

    /**
     * Шаг 1 (beforeCharge, запись pending) — в транзакции; провайдер — вне её, и к этому моменту pending уже
     * зафиксирован (его видит другое соединение); подтверждение и слушатель — во второй транзакции.
     */
    public function testPendingIsCommittedBeforeTheProviderAndSettledInASecondTransaction(): void
    {
        $log = new CallLog();
        $other = Fixtures::secondConnection($this->app);
        $provider = new class ($this->db, $other, $log) implements PaymentProvider {
            public function __construct(private Database $db, private Database $other, private CallLog $log)
            {
            }

            public function name(): string
            {
                return 'probe';
            }

            public function charge(int $amount, string $currency, string $email, string $reference, string $idempotencyKey): Charge
            {
                $row = $this->other->one('SELECT status, amount, currency, email, period_days FROM payments WHERE idempotency_key = ?', [$idempotencyKey]);
                $this->log->add('charge:intx=' . var_export($this->db->pdo()->inTransaction(), true) . ':' . json_encode($row));
                return new Charge('probe', true, 'pr-1');
            }

            public function status(string $idempotencyKey): ?Charge
            {
                return null;
            }
        };
        $listener = new class ($this->db, $log) implements PaymentListener {
            public function __construct(private Database $db, private CallLog $log)
            {
            }

            public function paid(string $sessionId, ?string $email, Subscription $subscription): void
            {
                $this->log->add("paid:$email:{$subscription->status->value}:intx=" . var_export($this->db->pdo()->inTransaction(), true));
            }
        };

        $result = $this->billingWith($provider, $listener)->checkout(
            $this->session,
            $this->profile,
            self::EMAIL,
            Uuid::v4(),
            beforeCharge: function () use ($log): void {
                $log->add('before:intx=' . var_export($this->db->pdo()->inTransaction(), true));
            },
        );

        self::assertTrue($result->charged);
        self::assertSame([
            'before:intx=true',
            'charge:intx=false:{"status":"pending","amount":2900,"currency":"RUB","email":"anna@example.ru","period_days":7}',
            'paid:anna@example.ru:active:intx=true',
        ], $log->lines);
        self::assertSame(
            [['provider' => 'probe', 'provider_payment_id' => 'pr-1', 'status' => 'succeeded']],
            $this->db->all('SELECT provider, provider_payment_id, status FROM payments WHERE profile_id = ?', [$this->profile]),
        );
    }

    /** Провайдер списал, а ответ потерян (таймаут, обрыв): pending остаётся, повтор доводит его без второго списания. */
    public function testChargedButAnswerLostThenRetrySettlesWithoutSecondCharge(): void
    {
        $this->provider->loseNextAnswer = true;
        $this->crashingCheckout();
        $pending = $this->payments();
        self::assertSame(['pending'], array_column($pending, 'status'));
        self::assertSame(2900, $pending[0]['amount']);
        self::assertNull($this->subscription());
        self::assertSame(0, $this->eventCount('payment_success'));
        self::assertSame(1, $this->db->one('SELECT IS_FREE_LOCK(?) AS f', [$this->billing->profileLock($this->profile)])['f'] ?? null);

        $result = $this->checkout();   // повторный клик — с новым ключом, но pending профиля важнее

        self::assertTrue($result->charged);
        self::assertCount(1, $this->provider->calls, 'второго списания быть не должно');
        self::assertSame([$pending[0]['idempotency_key']], $this->provider->statusCalls);
        $rows = $this->payments();
        self::assertSame(['succeeded'], array_column($rows, 'status'));
        self::assertSame([$pending[0]['idempotency_key']], array_column($rows, 'idempotency_key'));
        self::assertSame(['sp-1'], array_column($rows, 'provider_payment_id'));
        $sub = $this->subscription();
        self::assertNotNull($sub);
        self::assertTrue($sub->isTrial());
        self::assertSame(self::EMAIL, $this->sessionEmail());
        self::assertSame(1, $this->eventCount('payment_success'));
    }

    /** Списание прошло, но шаг 3 упал (здесь — слушатель): откатывается только подтверждение, не запись о платеже. */
    public function testFailureAfterChargeKeepsPendingAndRetrySettlesItOnce(): void
    {
        $failing = new class implements PaymentListener {
            public function paid(string $sessionId, ?string $email, Subscription $subscription): void
            {
                throw new \RuntimeException('crash after charge');
            }
        };
        try {
            $this->billingWith(listener: $failing)->checkout($this->session, $this->profile, self::EMAIL, null);
            self::fail('ожидали исключение');
        } catch (\RuntimeException $e) {
            self::assertSame('crash after charge', $e->getMessage());
        }
        self::assertSame(['pending'], array_column($this->payments(), 'status'));
        self::assertNull($this->subscription(), 'подписка откатилась вместе с подтверждением');
        self::assertCount(1, $this->provider->calls);

        $result = $this->billing->checkout($this->session, $this->profile, self::EMAIL, null);
        self::assertTrue($result->charged);
        self::assertCount(1, $this->provider->calls);
        self::assertSame(['succeeded'], array_column($this->payments(), 'status'));
        self::assertSame(1, $this->eventCount('payment_success'));
        self::assertSame(1, Fixtures::count($this->db, 'subscriptions', $this->profile));
    }

    /** Провайдер упал ДО списания: ключ ему неизвестен — повтор списывает с тем же ключом и той же суммой. */
    public function testProviderDownBeforeChargeRetryChargesWithTheSameKey(): void
    {
        $this->provider->failBeforeNextCharge = true;
        $this->crashingCheckout();
        $key = $this->payments()[0]['idempotency_key'] ?? null;
        self::assertSame([], $this->provider->calls);

        $this->checkout();
        self::assertSame([['amount' => 2900, 'currency' => 'RUB', 'email' => self::EMAIL, 'reference' => $this->session, 'key' => $key]], $this->provider->calls);
        self::assertSame(['succeeded'], array_column($this->payments(), 'status'));
    }

    /** Отказ по pending-платежу выясняется при повторе — failed и 402; следующая попытка — новый ключ. */
    public function testPendingThatTurnsOutDeclinedIsFailedThenNewAttempt(): void
    {
        $this->provider->succeed = false;
        $this->provider->loseNextAnswer = true;
        $this->crashingCheckout();
        try {
            $this->checkout();
            self::fail('ожидали 402');
        } catch (HttpError $e) {
            self::assertSame(402, $e->status);
        }
        self::assertSame(['failed'], array_column($this->payments(), 'status'));

        $this->provider->succeed = true;
        self::assertTrue($this->checkout()->charged);
        self::assertSame(['failed', 'succeeded'], array_column($this->payments(), 'status'));
        $keys = array_column($this->payments(), 'idempotency_key');
        self::assertNotSame($keys[0] ?? null, $keys[1] ?? null, 'новая попытка — новый ключ');
    }

    public function testReconcileSettlesOldPendingViaProviderStatus(): void
    {
        $this->provider->loseNextAnswer = true;
        $this->crashingCheckout();
        $this->clock->advance('+9 minutes');
        self::assertSame(0, $this->billing->reconcile(10)['checked'], 'молодой pending не трогаем: запрос может быть ещё жив');

        $this->clock->advance('+2 minutes');
        $summary = $this->billing->reconcile(10);

        self::assertSame(['checked' => 1, 'succeeded' => 1, 'failed' => 0, 'canceled' => 0, 'skipped' => 0, 'errors' => []], $summary);
        self::assertCount(1, $this->provider->calls, 'reconcile не списывает');
        self::assertSame(['succeeded'], array_column($this->payments(), 'status'));
        $sub = $this->subscription();
        self::assertNotNull($sub);
        self::assertEquals($this->clock->now()->modify('+7 days'), $sub->currentPeriodEnd, 'срок — от подтверждения');
        self::assertSame(self::EMAIL, $this->sessionEmail());
        self::assertSame(1, $this->eventCount('payment_success'));
        self::assertSame(0, $this->billing->reconcile(10)['checked']);
    }

    public function testReconcileFailsDeclinedAndCancelsUnknownPending(): void
    {
        $this->provider->succeed = false;
        $this->provider->loseNextAnswer = true;
        $this->crashingCheckout();
        $secondProfile = Uuid::v4();
        $secondSession = Fixtures::finishedSession($this->db, $secondProfile);
        $this->provider->failBeforeNextCharge = true;
        try {
            $this->billing->checkout($secondSession, $secondProfile, 'boris@example.ru', null);
            self::fail('ожидали исключение');
        } catch (\RuntimeException) {
        }
        $this->clock->advance('+1 hour');

        $summary = $this->billing->reconcile(10);

        self::assertSame(['checked' => 2, 'succeeded' => 0, 'failed' => 1, 'canceled' => 1, 'skipped' => 0, 'errors' => []], $summary);
        self::assertSame(['failed'], array_column($this->payments(), 'status'));
        self::assertSame([['status' => 'canceled']], $this->db->all('SELECT status FROM payments WHERE profile_id = ?', [$secondProfile]));
        self::assertNull($this->subscription());
        self::assertSame(0, Fixtures::count($this->db, 'subscriptions', $secondProfile));
    }

    public function testReconcileSkipsAProfileThatIsPayingRightNow(): void
    {
        $this->provider->loseNextAnswer = true;
        $this->crashingCheckout();
        $this->clock->advance('+1 hour');
        $other = Fixtures::secondConnection($this->app);
        $lock = $this->billing->profileLock($this->profile);
        self::assertSame(1, $other->one('SELECT GET_LOCK(?, 0) AS got', [$lock])['got'] ?? null);

        self::assertSame(['checked' => 1, 'succeeded' => 0, 'failed' => 0, 'canceled' => 0, 'skipped' => 1, 'errors' => []], $this->billing->reconcile(10));
        self::assertSame(['pending'], array_column($this->payments(), 'status'));

        $other->run('SELECT RELEASE_LOCK(?)', [$lock]);
        self::assertSame(1, $this->billing->reconcile(10)['succeeded']);
    }

    /** Новая cookie — новый профиль, но почта та же: пробный уже был, предлагается полная цена. */
    public function testTrialIsOncePerEmailAcrossProfiles(): void
    {
        $this->checkout();
        $profile = Uuid::v4();
        $session = Fixtures::finishedSession($this->db, $profile);

        try {
            // SessionState нового профиля показал пробный (о почте он не знает) — молча списать 399 ₽ нельзя.
            $this->billing->checkout($session, $profile, self::EMAIL, null);
            self::fail('ожидали PriceChanged');
        } catch (PriceChanged $e) {
            self::assertSame(['trial' => false, 'amount' => 39900, 'days' => 30], $e->offer->toArray());
        }
        try {
            $this->billing->checkout($session, $profile, self::EMAIL, null, expectedAmount: Plan::TRIAL_AMOUNT);
            self::fail('ожидали PriceChanged');
        } catch (PriceChanged) {
        }
        self::assertCount(1, $this->provider->calls);
        self::assertSame(0, Fixtures::count($this->db, 'payments', $profile), 'без подтверждения ничего не записано');

        // Человек увидел новую цену и согласился.
        $result = $this->billing->checkout($session, $profile, self::EMAIL, null, expectedAmount: Plan::AMOUNT);
        self::assertTrue($result->charged);
        self::assertSame(['trial' => false, 'amount' => 39900, 'days' => 30], $result->offer?->toArray());
        self::assertFalse($result->subscription->isTrial());
        self::assertSame([2900, 39900], array_column($this->provider->calls, 'amount'));
    }

    public function testDeclinedPaymentDoesNotUseUpTheTrialOfTheEmail(): void
    {
        $this->provider->succeed = false;
        try {
            $this->checkout();
            self::fail('ожидали 402');
        } catch (HttpError) {
        }
        $this->provider->succeed = true;
        $profile = Uuid::v4();
        $result = $this->billing->checkout(Fixtures::finishedSession($this->db, $profile), $profile, self::EMAIL, null, expectedAmount: Plan::TRIAL_AMOUNT);
        self::assertSame(2900, $result->offer?->amount);
    }

    public function testExpectedAmountMustMatchTheOffer(): void
    {
        try {
            $this->billing->checkout($this->session, $this->profile, self::EMAIL, null, expectedAmount: Plan::AMOUNT);
            self::fail('ожидали PriceChanged');
        } catch (PriceChanged $e) {
            self::assertSame(['trial' => true, 'amount' => 2900, 'days' => 7], $e->offer->toArray());
        }
        self::assertSame([], $this->provider->calls);
        self::assertSame([], $this->payments());
        $result = $this->billing->checkout($this->session, $this->profile, self::EMAIL, null, expectedAmount: Plan::TRIAL_AMOUNT);
        self::assertSame(2900, $result->offer?->amount);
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
     * параллельный запрос держит именованную блокировку профиля. Пока она занята, второй запрос ждёт,
     * ничего не списывает и получает 503 «попробуйте через минуту»; после первого — видит подписку.
     */
    public function testSecondConnectionWaitsForTheFirstPayment(): void
    {
        $other = Fixtures::secondConnection($this->app);
        self::assertSame(1, $other->one('SELECT GET_LOCK(?, 0) AS got', [$this->billing->profileLock($this->profile)])['got'] ?? null);
        $other->pdo()->beginTransaction();
        $otherKey = Uuid::v4();
        new PaymentRepository($other)->record($this->session, $this->profile, Plan::TRIAL_AMOUNT, Plan::CURRENCY, 'scripted', 'sp-other', $otherKey, PaymentStatus::Succeeded, $this->clock->now());
        new SubscriptionRepository($other)->activate($this->profile, \Iq\Billing\Offer::for(null), $this->clock->now());

        $impatient = $this->billingWith(lockTimeoutSec: 1);
        $started = microtime(true);
        try {
            $impatient->checkout($this->session, $this->profile, self::EMAIL, Uuid::v4());
            self::fail('пока первый платёж не завершён, второй не должен пройти');
        } catch (HttpError $e) {
            $waited = microtime(true) - $started;
            self::assertGreaterThanOrEqual(0.9, $waited, 'второй запрос должен был ждать');
            self::assertLessThan(5.0, $waited, 'ждать должен именованную блокировку, а не строку подписки');
            self::assertSame(503, $e->status);
            self::assertSame('Платёж уже обрабатывается. Попробуйте через минуту.', $e->detail);
            self::assertSame(['Retry-After' => '10'], $e->headers);
        }
        self::assertSame([], $this->provider->calls);
        self::assertFalse($this->db->pdo()->inTransaction());
        self::assertSame(1, $other->one('SELECT IS_FREE_LOCK(?) AS f', [$this->billing->emailLock(self::EMAIL)])['f'] ?? null, 'почту не держим, раз профиль не взяли');

        $other->pdo()->commit();
        $other->run('SELECT RELEASE_LOCK(?)', [$this->billing->profileLock($this->profile)]);

        $result = $impatient->checkout($this->session, $this->profile, self::EMAIL, Uuid::v4());
        self::assertFalse($result->charged);
        self::assertSame([], $this->provider->calls);
        self::assertSame(['succeeded'], array_column($this->payments(), 'status'));
    }

    /** Та же почта платит с другого профиля прямо сейчас — ждём его, а не даём второй пробный. */
    public function testSameEmailOnAnotherProfileWaitsForTheEmailLock(): void
    {
        $other = Fixtures::secondConnection($this->app);
        $emailLock = $this->billing->emailLock(self::EMAIL);
        self::assertSame(1, $other->one('SELECT GET_LOCK(?, 0) AS got', [$emailLock])['got'] ?? null);
        try {
            $this->billingWith(lockTimeoutSec: 1)->checkout($this->session, $this->profile, self::EMAIL, null);
            self::fail('ожидали 503');
        } catch (HttpError $e) {
            self::assertSame(503, $e->status);
        }
        self::assertSame(1, $other->one('SELECT IS_FREE_LOCK(?) AS f', [$this->billing->profileLock($this->profile)])['f'] ?? null, 'профиль отпущен');
        $other->run('SELECT RELEASE_LOCK(?)', [$emailLock]);
        self::assertSame([], $this->provider->calls);
    }

    public function testLockNamesArePrefixedWithTheDatabase(): void
    {
        $prefix = $this->db->lockName('');
        self::assertMatchesRegularExpression('/^iq:[0-9a-f]{8}:$/', $prefix);
        self::assertSame($prefix . 'billing:' . $this->profile, $this->billing->profileLock($this->profile));
        self::assertSame($prefix . 'email:' . sha1(self::EMAIL), $this->billing->emailLock(self::EMAIL));
    }

    public function testLocksAreReleasedAfterCheckoutAndAfterFailure(): void
    {
        $other = Fixtures::secondConnection($this->app);
        $free = fn (): array => [
            $other->one('SELECT IS_FREE_LOCK(?) AS free', [$this->billing->profileLock($this->profile)])['free'] ?? null,
            $other->one('SELECT IS_FREE_LOCK(?) AS free', [$this->billing->emailLock(self::EMAIL)])['free'] ?? null,
        ];
        $this->provider->succeed = false;
        try {
            $this->checkout();
            self::fail('ожидали 402');
        } catch (HttpError) {
        }
        self::assertSame([1, 1], $free());
        $this->provider->succeed = true;
        $this->provider->loseNextAnswer = true;
        $this->crashingCheckout();
        self::assertSame([1, 1], $free());
        $this->checkout();
        self::assertSame([1, 1], $free());
    }
}
