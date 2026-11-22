<?php

declare(strict_types=1);

namespace Iq\Billing;

use DateTimeImmutable;
use Iq\Infra\Database;
use Iq\Infra\Time;
use Iq\Infra\Uuid;

/**
 * Журнал платежей: каждая попытка списания — строка, и удачная, и нет.
 * Строка появляется в статусе pending ДО обращения к провайдеру (см. Billing), поэтому хранит всё,
 * чтобы довести платёж без исходного запроса: сумму, валюту, почту, срок, ключ идемпотентности.
 *
 * @phpstan-type PaymentRow array{id: int, session_id: string, profile_id: string, email: string|null,
 *     created_at: DateTimeImmutable, amount: int, currency: string, period_days: int|null, provider: string,
 *     provider_payment_id: string|null, idempotency_key: string, status: PaymentStatus}
 */
final readonly class PaymentRepository
{
    private const string COLUMNS = 'id, session_id, profile_id, email, created_at, amount, currency, period_days,
        provider, provider_payment_id, idempotency_key, status';

    public function __construct(private Database $db)
    {
    }

    /**
     * @param int $amount копейки
     * @param int|null $periodDays на сколько дней платёж открывает доступ (обязателен для pending)
     * @throws \PDOException если такой ключ идемпотентности уже есть (уникальный индекс)
     */
    public function record(
        string $sessionId,
        string $profileId,
        int $amount,
        string $currency,
        string $provider,
        ?string $providerPaymentId,
        string $idempotencyKey,
        PaymentStatus $status,
        DateTimeImmutable $now,
        ?string $email = null,
        ?int $periodDays = null,
    ): int {
        if ($amount <= 0) {
            throw new \InvalidArgumentException("Сумма платежа должна быть положительной: $amount");
        }
        if (!Uuid::isValid($idempotencyKey)) {
            throw new \InvalidArgumentException('Ключ идемпотентности должен быть UUIDv4');
        }
        if ($status === PaymentStatus::Pending && ($periodDays === null || $periodDays <= 0)) {
            throw new \InvalidArgumentException('У незавершённого платежа должен быть срок доступа');
        }
        $this->db->run(
            'INSERT INTO payments (session_id, profile_id, email, created_at, amount, currency, period_days, provider, provider_payment_id, idempotency_key, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$sessionId, $profileId, $email, Time::toDb($now), $amount, $currency, $periodDays, $provider, $providerPaymentId, $idempotencyKey, $status->value],
        );
        return $this->db->lastInsertId();
    }

    /** @return PaymentRow|null */
    public function find(int $id, bool $forUpdate = false): ?array
    {
        $row = $this->db->one('SELECT ' . self::COLUMNS . ' FROM payments WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
        return $row === null ? null : self::hydrate($row);
    }

    /** @return PaymentRow|null */
    public function findByIdempotencyKey(string $idempotencyKey): ?array
    {
        $row = $this->db->one('SELECT ' . self::COLUMNS . ' FROM payments WHERE idempotency_key = ?', [$idempotencyKey]);
        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Незавершённый платёж профиля (самый ранний). Под блокировкой профиля новый pending не появится,
     * пока этот не доведён, поэтому больше одного бывает только после ручного вмешательства.
     *
     * @return PaymentRow|null
     */
    public function pendingOfProfile(string $profileId): ?array
    {
        $row = $this->db->one(
            'SELECT ' . self::COLUMNS . ' FROM payments WHERE profile_id = ? AND status = ? ORDER BY id LIMIT 1',
            [$profileId, PaymentStatus::Pending->value],
        );
        return $row === null ? null : self::hydrate($row);
    }

    /**
     * Незавершённые платежи, созданные раньше $before, — для cron reconcile.php.
     *
     * @return list<PaymentRow>
     */
    public function pendingBefore(DateTimeImmutable $before, int $limit): array
    {
        return array_map(self::hydrate(...), $this->db->all(
            'SELECT ' . self::COLUMNS . ' FROM payments WHERE status = ? AND created_at < ? ORDER BY id LIMIT ?',
            [PaymentStatus::Pending->value, Time::toDb($before), $limit],
        ));
    }

    /** Был ли по этой почте (нормализованной) успешный платёж — с любого профиля. */
    public function emailHasPaid(string $email): bool
    {
        return $this->db->one(
            'SELECT 1 AS paid FROM payments WHERE email = ? AND status = ? LIMIT 1',
            [$email, PaymentStatus::Succeeded->value],
        ) !== null;
    }

    /** Сколько попыток списания (любого исхода) записано у профиля. */
    public function countByProfile(string $profileId): int
    {
        $n = $this->db->one('SELECT COUNT(*) AS n FROM payments WHERE profile_id = ?', [$profileId])['n'] ?? null;
        return is_int($n) ? $n : throw new \UnexpectedValueException('payments: COUNT не целое');
    }

    /**
     * Смена статуса по конечному автомату (подтверждение после ответа провайдера, webhook'и).
     * Строка блокируется, чтобы два одновременных уведомления не прошли проверку оба.
     * $provider и $providerPaymentId — из ответа провайдера; null — оставить как есть.
     *
     * @throws \DomainException нет платежа или переход запрещён
     */
    public function transition(int $id, PaymentStatus $to, ?string $provider = null, ?string $providerPaymentId = null): void
    {
        $this->db->transaction(function () use ($id, $to, $provider, $providerPaymentId): void {
            $row = $this->db->one('SELECT status FROM payments WHERE id = ? FOR UPDATE', [$id]);
            $current = is_string($row['status'] ?? null) ? PaymentStatus::from($row['status']) : throw new \DomainException("Платёж $id не найден");
            $this->db->run(
                'UPDATE payments SET status = ?, provider = COALESCE(?, provider), provider_payment_id = COALESCE(?, provider_payment_id) WHERE id = ?',
                [$current->transitionTo($to)->value, $provider, $providerPaymentId, $id],
            );
        });
    }

    /**
     * @param array<string, mixed> $row
     * @return PaymentRow
     */
    private static function hydrate(array $row): array
    {
        $str = static fn (string $k): string => is_string($row[$k] ?? null) ? $row[$k] : throw new \UnexpectedValueException("payments.$k");
        $int = static fn (string $k): int => is_int($row[$k] ?? null) ? $row[$k] : throw new \UnexpectedValueException("payments.$k");
        return [
            'id' => $int('id'),
            'session_id' => $str('session_id'),
            'profile_id' => $str('profile_id'),
            'email' => ($row['email'] ?? null) === null ? null : $str('email'),
            'created_at' => Time::fromDb($str('created_at')),
            'amount' => $int('amount'),
            'currency' => $str('currency'),
            'period_days' => ($row['period_days'] ?? null) === null ? null : $int('period_days'),
            'provider' => $str('provider'),
            'provider_payment_id' => ($row['provider_payment_id'] ?? null) === null ? null : $str('provider_payment_id'),
            'idempotency_key' => $str('idempotency_key'),
            'status' => PaymentStatus::from($str('status')),
        ];
    }
}
