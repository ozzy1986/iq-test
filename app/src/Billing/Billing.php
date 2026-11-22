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
 * Блокировки. Повторный клик и два параллельных запроса одного профиля не должны списать деньги дважды.
 * Строку подписки блокируем SELECT … FOR UPDATE, но при первой оплате строки ещё нет, а блокировка
 * несуществующей строки в InnoDB — это gap-блокировка, совместимая с такой же у соседа: оба запроса
 * прошли бы проверку, оба списали бы деньги, и лишь на вставке один упал бы в deadlock — после того, как
 * провайдер уже списал. Откат вернул бы строки в БД, но не деньги. Поэтому весь checkout профиля идёт
 * под именованной блокировкой GET_LOCK (по одной на профиль): её берём до транзакции и отпускаем после
 * фиксации, так что следующий запрос видит уже зафиксированную подписку. Уникальный profile_id и
 * INSERT … ON DUPLICATE KEY UPDATE — вторая линия обороны: двух строк подписки не будет в любом случае.
 */
final readonly class Billing
{
    public const string DECLINED = 'Платёж не прошёл. Попробуйте ещё раз.';

    public function __construct(
        private Database $db,
        private SubscriptionRepository $subscriptions,
        private PaymentRepository $payments,
        private AccessPolicy $policy,
        private PaymentProvider $provider,
        private Clock $clock,
        private int $lockTimeoutSec = 10,
    ) {
    }

    /** Имя именованной блокировки профиля (≤ 64 символов — ограничение MySQL). */
    public static function lockName(string $profileId): string
    {
        return 'iq_billing:' . $profileId;
    }

    /**
     * Оплата подписки. Если доступ уже есть — ничего не списывает (повторный клик безопасен).
     * Неудачное списание записывается и фиксируется, затем — 402.
     *
     * Транзакцией управляет сам метод (вызывать вне транзакции): иначе запись о неудаче откатилась бы
     * вместе с внешней. Работа контроллера внутри той же транзакции — через хуки:
     *
     * @param string|null $idempotencyKey UUIDv4 на одну попытку оплаты; уходит и провайдеру.
     *        null — ключ выводится из профиля и числа уже записанных попыток (attemptKey): повтор после
     *        потерянного ответа провайдера (у нас откат, ничего не записано) придёт с тем же ключом,
     *        и провайдер вернёт прежний платёж вместо второго списания
     * @param (Closure(): void)|null $beforeCharge первым делом в транзакции, под блокировкой профиля:
     *        заблокировать строку прохождения, проверить её статус. Исключение — без списания и без записей.
     * @param (Closure(Subscription): void)|null $afterPaid после успешной оплаты, до фиксации:
     *        сохранить почту, записать событие payment_success.
     * @throws HttpError 402, если провайдер отказал
     * @throws \RuntimeException если блокировку профиля не удалось получить за $lockTimeoutSec
     */
    public function checkout(
        string $sessionId,
        string $profileId,
        string $email,
        ?string $idempotencyKey,
        ?Closure $beforeCharge = null,
        ?Closure $afterPaid = null,
    ): CheckoutResult {
        if (!Uuid::isValid($profileId) || ($idempotencyKey !== null && !Uuid::isValid($idempotencyKey))) {
            throw new \InvalidArgumentException('profile_id и ключ идемпотентности должны быть UUIDv4');
        }
        if ($this->db->pdo()->inTransaction()) {
            throw new \LogicException('Billing::checkout сам управляет транзакцией — вызывайте его вне транзакции');
        }

        $this->lock($profileId);
        try {
            $result = $this->db->transaction(fn () => $this->checkoutLocked($sessionId, $profileId, $email, $idempotencyKey, $beforeCharge, $afterPaid));
        } finally {
            // Только после фиксации: следующий запрос профиля должен увидеть результат этого.
            $this->unlock($profileId);
        }
        return $result ?? throw new HttpError(402, self::DECLINED);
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
     * Пока попытка не записана (ответ провайдера потерян, транзакция откатилась), номер не растёт и ключ
     * повторяется; записанная попытка (удачная или нет) сдвигает номер, и следующая оплата — новый ключ.
     */
    public static function attemptKey(string $profileId, int $attempt): string
    {
        $b = substr(hash('sha256', "iq-checkout|$profileId|$attempt", true), 0, 16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** @return CheckoutResult|null null — провайдер отказал, неудачная попытка записана */
    private function checkoutLocked(string $sessionId, string $profileId, string $email, ?string $key, ?Closure $beforeCharge, ?Closure $afterPaid): ?CheckoutResult
    {
        if ($beforeCharge !== null) {
            $beforeCharge();
        }
        // Под блокировкой профиля число попыток не меняется до конца транзакции.
        $key ??= self::attemptKey($profileId, $this->payments->countByProfile($profileId));

        // Тот же ключ — тот же ответ: запрос уже обработан, провайдера не трогаем.
        $previous = $this->payments->findByIdempotencyKey($key);
        if ($previous !== null) {
            if ($previous['profile_id'] !== $profileId) {
                throw new \DomainException('Ключ идемпотентности уже использован другим профилем');
            }
            return match ($previous['status']) {
                PaymentStatus::Succeeded => new CheckoutResult(
                    $this->subscriptions->findByProfile($profileId, forUpdate: true) ?? throw new \LogicException('Оплата есть, подписки нет'),
                    charged: false,
                ),
                PaymentStatus::Failed, PaymentStatus::Canceled => null,
                PaymentStatus::Pending => throw new \LogicException('Платёж по этому ключу ещё в обработке'),
            };
        }

        // FOR UPDATE — только для уже существующей строки (блокировка записи). Несуществующую строку
        // FOR UPDATE запер бы gap-блокировкой, общей с первыми оплатами ДРУГИХ профилей (их GET_LOCK не
        // разделяет): две вставки после списаний — deadlock и откат уже оплаченной транзакции.
        // Без строки блокировать нечего: оплаты этого профиля разводит GET_LOCK, а отмена без строки ничего не делает.
        $sub = $this->subscriptions->findByProfile($profileId);
        if ($sub !== null) {
            $sub = $this->subscriptions->findByProfile($profileId, forUpdate: true);
        }
        if ($this->policy->hasAccess($sub)) {
            return new CheckoutResult($sub ?? throw new \LogicException('Доступ без подписки'), charged: false);
        }

        $offer = $this->policy->offer($sub);
        $now = $this->clock->now();
        $charge = $this->provider->charge($offer->amount, Plan::CURRENCY, $email, $sessionId, $key);
        $paymentId = $this->payments->record(
            $sessionId,
            $profileId,
            $offer->amount,
            Plan::CURRENCY,
            $charge->provider,
            $charge->providerPaymentId,
            $key,
            $charge->succeeded ? PaymentStatus::Succeeded : PaymentStatus::Failed,
            $now,
        );
        if (!$charge->succeeded) {
            return null;  // транзакция зафиксируется вместе с записью о неудаче, 402 — уже после
        }

        $sub = $this->subscriptions->activate($profileId, $offer, $now);
        if ($afterPaid !== null) {
            $afterPaid($sub);
        }
        return new CheckoutResult($sub, charged: true, offer: $offer, paymentId: $paymentId);
    }

    private function lock(string $profileId): void
    {
        $got = $this->db->one('SELECT GET_LOCK(?, ?) AS got', [self::lockName($profileId), $this->lockTimeoutSec])['got'] ?? null;
        if ($got !== 1) {
            // 0 — не дождались (параллельная оплата того же профиля зависла), NULL — ошибка сервера.
            throw new \RuntimeException("Не удалось получить блокировку оплаты профиля $profileId");
        }
    }

    private function unlock(string $profileId): void
    {
        $this->db->run('SELECT RELEASE_LOCK(?)', [self::lockName($profileId)]);
    }
}
