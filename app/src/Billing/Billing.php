<?php

declare(strict_types=1);

namespace Iq\Billing;

use Closure;
use Iq\Http\HttpError;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Uuid;

/**
 * Оформление и отмена подписки. Сумму берём только из тарифа — снаружи её не передать.
 *
 * Платёж — в три шага, деньги ни на одном не теряются:
 *  1. Транзакция 1 (под блокировкой профиля): проверки, предложение, строка payments в статусе pending
 *     с ключом идемпотентности, суммой, валютой, почтой и сроком — и COMMIT. Теперь о попытке списания
 *     знает база, что бы ни случилось дальше.
 *  2. Провайдер — вне транзакции (блокировка профиля ещё держится): ни одна строка не заперта на время
 *     сетевого запроса, а откат у нас уже не может «забыть» списание.
 *  3. Транзакция 2: pending → succeeded | failed (конечный автомат PaymentStatus), при успехе — подписка
 *     и PaymentListener (почта на прохождение, событие payment_success).
 * Упали между 2 и 3 (таймаут провайдера, ошибка в шаге 3, процесс убит) — строка остаётся pending.
 * Следующая оплата профиля сначала доводит её: спрашивает у провайдера исход по ключу (status) и, если
 * он списал, подтверждает без второго списания; если ключа он не видел — списывает с ТЕМ ЖЕ ключом.
 * Брошенные pending доводит cron app/cron/reconcile.php.
 *
 * Статус прохождения. beforeCharge проверяет «тест завершён» в транзакции 1 под блокировкой строки
 * прохождения. В транзакции 2 повторной проверки нет намеренно: finished — конечный статус, обратно
 * в started прохождение не переходит, так что проверенное в шаге 1 верно и в шаге 3. Поэтому же
 * подтверждение из cron (без запроса и без beforeCharge) безопасно.
 *
 * Блокировки. Повторный клик и два параллельных запроса одного профиля не должны списать деньги дважды.
 * Строку подписки при первой оплате не заблокировать (её нет, а gap-блокировка совместима с такой же
 * у соседа), поэтому весь checkout профиля идёт под именованной блокировкой GET_LOCK (по одной на
 * профиль): следующий запрос видит уже доведённый платёж. Вторая блокировка — на почту (берётся после
 * профильной, порядок всегда один — взаимной блокировки нет): два профиля с одной почтой не получат
 * два пробных периода одновременно. Имена — с приставкой базы (Database::lockName). Не дождались —
 * 503 с Retry-After. Уникальный profile_id подписки и INSERT … ON DUPLICATE KEY UPDATE — вторая линия
 * обороны: двух строк подписки не будет в любом случае.
 *
 * @phpstan-import-type PaymentRow from PaymentRepository
 */
final readonly class Billing
{
    public const string DECLINED = 'Платёж не прошёл. Попробуйте ещё раз.';
    public const string BUSY = 'Платёж уже обрабатывается. Попробуйте через минуту.';
    public const int BUSY_RETRY_AFTER_SEC = 10;

    public function __construct(
        private Database $db,
        private SubscriptionRepository $subscriptions,
        private PaymentRepository $payments,
        private AccessPolicy $policy,
        private PaymentProvider $provider,
        private Clock $clock,
        private PaymentListener $listener,
        private int $lockTimeoutSec = 10,
    ) {
    }

    /** Имя именованной блокировки оплаты профиля. */
    public function profileLock(string $profileId): string
    {
        return $this->db->lockName('billing:' . $profileId);
    }

    /** Имя блокировки почты: хэш, а не сама почта — имена блокировок видны в списке процессов MySQL. */
    public function emailLock(string $email): string
    {
        return $this->db->lockName('email:' . sha1($email));
    }

    /**
     * Оплата подписки. Если доступ уже есть — ничего не списывает (повторный клик безопасен).
     * Неудачное списание записывается и фиксируется, затем — 402.
     *
     * Транзакциями управляет сам метод (вызывать вне транзакции): иначе pending-строка не была бы
     * зафиксирована до обращения к провайдеру.
     *
     * @param string|null $idempotencyKey UUIDv4 на одну попытку оплаты; уходит и провайдеру.
     *        null — ключ выводится из профиля и числа уже записанных попыток (attemptKey)
     * @param (Closure(): void)|null $beforeCharge первым делом в транзакции 1, под блокировкой профиля:
     *        заблокировать строку прохождения, проверить её статус. Исключение — без списания и без записей.
     * @param int|null $expectedAmount сумма, которую видел человек (копейки). Сумма к оплате с ней не
     *        совпала — PriceChanged, ничего не списано. null — сравниваем с предложением из SessionState
     *        (оно знает только профиль, не почту)
     * @throws HttpError 402 — провайдер отказал; 503 — блокировку не дождались (параллельная оплата)
     * @throws PriceChanged сумма к оплате отличается от показанной
     */
    public function checkout(
        string $sessionId,
        string $profileId,
        string $email,
        ?string $idempotencyKey,
        ?Closure $beforeCharge = null,
        ?int $expectedAmount = null,
    ): CheckoutResult {
        if (!Uuid::isValid($profileId) || ($idempotencyKey !== null && !Uuid::isValid($idempotencyKey))) {
            throw new \InvalidArgumentException('profile_id и ключ идемпотентности должны быть UUIDv4');
        }
        if ($this->db->pdo()->inTransaction()) {
            throw new \LogicException('Billing::checkout сам управляет транзакциями — вызывайте его вне транзакции');
        }

        $locks = $this->lockAll([$this->profileLock($profileId), $this->emailLock($email)]);
        try {
            $step = $this->db->transaction(fn () => $this->open($sessionId, $profileId, $email, $idempotencyKey, $beforeCharge, $expectedAmount));
            if (!is_array($step)) {
                return $step ?? throw new HttpError(402, self::DECLINED);
            }
            [$payment, $fresh] = $step;
            // Шаг 2 — вне транзакции. Исключение здесь оставляет pending: его доведёт повтор или cron.
            $charge = $fresh ? $this->charge($payment, $email) : ($this->provider->status($payment['idempotency_key']) ?? $this->charge($payment, $email));
            $result = $this->settle($payment['id'], $charge);
        } finally {
            // Только после шага 3: следующий запрос профиля должен увидеть доведённый платёж.
            $this->unlockAll($locks);
        }
        return $result ?? throw new HttpError(402, self::DECLINED);
    }

    /**
     * Доводит зависшие pending-платежи старше $olderThanMinutes (cron reconcile.php): спрашивает
     * у провайдера исход по ключу. Списал — подтверждаем, как в шаге 3; отказал — failed; ключа не видел —
     * canceled: раз блокировка профиля свободна, запроса к провайдеру в полёте нет, и списания не было.
     * Профиль, который сейчас платит (блокировка занята), пропускаем — его доведёт сам запрос.
     *
     * @return array{checked: int, succeeded: int, failed: int, canceled: int, skipped: int, errors: list<string>}
     */
    public function reconcile(int $olderThanMinutes, int $limit = 100): array
    {
        if ($this->db->pdo()->inTransaction()) {
            throw new \LogicException('Billing::reconcile сам управляет транзакциями — вызывайте его вне транзакции');
        }
        $out = ['checked' => 0, 'succeeded' => 0, 'failed' => 0, 'canceled' => 0, 'skipped' => 0, 'errors' => []];
        $before = $this->clock->now()->modify("-$olderThanMinutes minutes");
        foreach ($this->payments->pendingBefore($before, $limit) as $payment) {
            $out['checked']++;
            $lock = $this->profileLock($payment['profile_id']);
            if (!$this->tryLock($lock, 0)) {
                $out['skipped']++;
                continue;
            }
            try {
                $current = $this->payments->find($payment['id']);
                if ($current === null || $current['status'] !== PaymentStatus::Pending) {
                    $out['skipped']++;  // довёл запрос, пока мы ждали своей очереди
                    continue;
                }
                $charge = $this->provider->status($payment['idempotency_key']);
                if ($charge === null) {
                    $this->payments->transition($payment['id'], PaymentStatus::Canceled);
                    $out['canceled']++;
                } elseif ($this->settle($payment['id'], $charge) !== null) {
                    $out['succeeded']++;
                } else {
                    $out['failed']++;
                }
            } catch (\Throwable $e) {
                // Один сбойный платёж не должен мешать остальным; он останется pending до следующего запуска.
                $out['errors'][] = "платёж {$payment['id']}: " . $e::class . ': ' . $e->getMessage();
            } finally {
                $this->unlockAll([$lock]);
            }
        }
        return $out;
    }

    /**
     * Отмена: active → canceled, доступ остаётся до конца оплаченного периода. Идемпотентно.
     *
     * @param (Closure(Subscription): void)|null $onCanceled только при настоящей смене статуса (событие subscription_cancel)
     * @return Subscription|null null — подписки у профиля нет
     */
    public function cancel(string $profileId, ?Closure $onCanceled = null): ?Subscription
    {
        return $this->db->transaction(function () use ($profileId, $onCanceled): ?Subscription {
            $sub = $this->subscriptions->findByProfile($profileId, forUpdate: true);
            if ($sub === null || !$this->subscriptions->cancel($profileId, $this->clock->now())) {
                return $sub;
            }
            $sub = $this->subscriptions->findByProfile($profileId) ?? throw new \LogicException('Подписка пропала');
            if ($onCanceled !== null) {
                $onCanceled($sub);
            }
            return $sub;
        });
    }

    /**
     * Ключ идемпотентности попытки номер $attempt (0, 1, …) профиля — UUIDv4 из SHA-256.
     * Попытка записывается (pending) до списания, так что номер сдвигается сразу; повтор после сбоя
     * берёт ключ из самой pending-строки, а не выводит новый.
     */
    public static function attemptKey(string $profileId, int $attempt): string
    {
        $b = substr(hash('sha256', "iq-checkout|$profileId|$attempt", true), 0, 16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * Шаг 1 (в транзакции). Итог без обращения к провайдеру — CheckoutResult (доступ уже есть) или null
     * (эта попытка уже отклонена); иначе — pending-платёж, который надо провести, и новый ли он.
     *
     * @return CheckoutResult|null|array{0: PaymentRow, 1: bool}
     */
    private function open(string $sessionId, string $profileId, string $email, ?string $key, ?Closure $beforeCharge, ?int $expectedAmount): CheckoutResult|array|null
    {
        if ($beforeCharge !== null) {
            $beforeCharge();
        }
        // Недоведённый платёж профиля — первым делом: новая попытка рядом с ним могла бы списать второй раз.
        $pending = $this->payments->pendingOfProfile($profileId);
        if ($pending !== null) {
            return [$pending, false];
        }

        // Под блокировкой профиля число попыток не меняется до её снятия.
        $key ??= self::attemptKey($profileId, $this->payments->countByProfile($profileId));
        // Тот же ключ — тот же ответ: запрос уже обработан, провайдера не трогаем.
        $previous = $this->payments->findByIdempotencyKey($key);
        if ($previous !== null) {
            if ($previous['profile_id'] !== $profileId) {
                throw new \DomainException('Ключ идемпотентности уже использован другим профилем');
            }
            return match ($previous['status']) {
                PaymentStatus::Succeeded => new CheckoutResult(
                    $this->subscriptions->findByProfile($profileId) ?? throw new \LogicException('Оплата есть, подписки нет'),
                    charged: false,
                ),
                PaymentStatus::Failed, PaymentStatus::Canceled => null,
                PaymentStatus::Pending => [$previous, false],
            };
        }

        // Здесь только читаем: подписку меняет шаг 3, а оплаты профиля разводит GET_LOCK. FOR UPDATE
        // несуществующей строки взял бы gap-блокировку, общую с первыми оплатами других профилей.
        $sub = $this->subscriptions->findByProfile($profileId);
        if ($this->policy->hasAccess($sub)) {
            return new CheckoutResult($sub ?? throw new \LogicException('Доступ без подписки'), charged: false);
        }

        $offer = Offer::for($sub, $this->payments->emailHasPaid($email));
        // Списываем только ту сумму, которую человек видел: иначе — 409 с новой ценой, без записей.
        if ($offer->amount !== ($expectedAmount ?? $this->policy->offer($sub)->amount)) {
            throw new PriceChanged($offer);
        }
        $id = $this->payments->record(
            $sessionId,
            $profileId,
            $offer->amount,
            Plan::CURRENCY,
            $this->provider->name(),
            null,
            $key,
            PaymentStatus::Pending,
            $this->clock->now(),
            $email,
            $offer->days,
        );
        return [$this->payments->find($id) ?? throw new \LogicException("Платёж $id не записался"), true];
    }

    /**
     * Шаг 2: списание ровно той суммы, что записана в pending-строке, с её ключом.
     *
     * @param PaymentRow $payment
     */
    private function charge(array $payment, string $email): Charge
    {
        return $this->provider->charge(
            $payment['amount'],
            $payment['currency'],
            $payment['email'] ?? $email,
            $payment['session_id'],
            $payment['idempotency_key'],
        );
    }

    /**
     * Шаг 3 (своя транзакция): pending → succeeded | failed и, при успехе, подписка + PaymentListener.
     * Исключение откатывает всё, платёж остаётся pending — его доведёт повтор или cron.
     *
     * @return CheckoutResult|null null — провайдер отказал
     */
    private function settle(int $paymentId, Charge $charge): ?CheckoutResult
    {
        return $this->db->transaction(function () use ($paymentId, $charge): ?CheckoutResult {
            $payment = $this->payments->find($paymentId, forUpdate: true) ?? throw new \LogicException("Платёж $paymentId пропал");
            $profileId = $payment['profile_id'];
            if ($payment['status'] !== PaymentStatus::Pending) {
                // Уже доведён другим путём: отвечаем по его итогу и ничего не повторяем.
                return $payment['status'] === PaymentStatus::Succeeded
                    ? new CheckoutResult($this->subscriptions->findByProfile($profileId) ?? throw new \LogicException('Оплата есть, подписки нет'), charged: false)
                    : null;
            }
            $this->payments->transition(
                $paymentId,
                $charge->succeeded ? PaymentStatus::Succeeded : PaymentStatus::Failed,
                $charge->provider,
                $charge->providerPaymentId,
            );
            if (!$charge->succeeded) {
                return null;
            }

            $offer = Offer::ofPayment($payment['amount'], $payment['period_days'] ?? throw new \LogicException("У платежа $paymentId нет срока"));
            // Существующую строку подписки запираем (с ней может работать отмена); несуществующую — нет, см. open().
            if ($this->subscriptions->findByProfile($profileId) !== null) {
                $this->subscriptions->findByProfile($profileId, forUpdate: true);
            }
            $sub = $this->subscriptions->activate($profileId, $offer, $this->clock->now());
            $this->listener->paid($payment['session_id'], $payment['email'], $sub);
            return new CheckoutResult($sub, charged: true, offer: $offer, paymentId: $paymentId);
        });
    }

    /**
     * Берёт блокировки по порядку; не дождались любой — отпускает взятые и отвечает 503.
     *
     * @param list<string> $names
     * @return list<string> взятые блокировки
     */
    private function lockAll(array $names): array
    {
        $taken = [];
        foreach ($names as $name) {
            if (!$this->tryLock($name, $this->lockTimeoutSec)) {
                $this->unlockAll($taken);
                // 0 — не дождались (параллельная оплата того же профиля или почты идёт долго), NULL — ошибка сервера.
                throw new HttpError(503, self::BUSY, ['Retry-After' => (string) self::BUSY_RETRY_AFTER_SEC]);
            }
            $taken[] = $name;
        }
        return $taken;
    }

    private function tryLock(string $name, int $timeoutSec): bool
    {
        return ($this->db->one('SELECT GET_LOCK(?, ?) AS got', [$name, $timeoutSec])['got'] ?? null) === 1;
    }

    /** @param list<string> $names */
    private function unlockAll(array $names): void
    {
        foreach (array_reverse($names) as $name) {
            $this->db->run('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }
}
