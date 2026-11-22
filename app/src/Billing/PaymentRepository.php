<?php

declare(strict_types=1);

namespace Iq\Billing;

use DateTimeImmutable;
use Iq\Infra\Database;
use Iq\Infra\Time;
use Iq\Infra\Uuid;

/**
 * Журнал платежей: каждая попытка списания — строка, и удачная, и нет.
 *
 * @phpstan-type PaymentRow array{id: int, session_id: string, profile_id: string, created_at: DateTimeImmutable,
 *     amount: int, currency: string, provider: string, provider_payment_id: string|null,
 *     idempotency_key: string, status: PaymentStatus}
 */
final readonly class PaymentRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * @param int $amount копейки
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
    ): int {
        if ($amount <= 0) {
            throw new \InvalidArgumentException("Сумма платежа должна быть положительной: $amount");
        }
        if (!Uuid::isValid($idempotencyKey)) {
            throw new \InvalidArgumentException('Ключ идемпотентности должен быть UUIDv4');
        }
        $this->db->run(
            'INSERT INTO payments (session_id, profile_id, created_at, amount, currency, provider, provider_payment_id, idempotency_key, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$sessionId, $profileId, Time::toDb($now), $amount, $currency, $provider, $providerPaymentId, $idempotencyKey, $status->value],
        );
        return $this->db->lastInsertId();
    }

    /** @return PaymentRow|null */
    public function findByIdempotencyKey(string $idempotencyKey): ?array
    {
        $row = $this->db->one(
            'SELECT id, session_id, profile_id, created_at, amount, currency, provider, provider_payment_id, idempotency_key, status
             FROM payments WHERE idempotency_key = ?',
            [$idempotencyKey],
        );
        return $row === null ? null : self::hydrate($row);
    }

    /** Сколько попыток списания (любого исхода) записано у профиля. */
    public function countByProfile(string $profileId): int
    {
        $n = $this->db->one('SELECT COUNT(*) AS n FROM payments WHERE profile_id = ?', [$profileId])['n'] ?? null;
        return is_int($n) ? $n : throw new \UnexpectedValueException('payments: COUNT не целое');
    }

    /**
     * Смена статуса по конечному автомату (для webhook'ов настоящего провайдера).
     * Строка блокируется, чтобы два одновременных уведомления не прошли проверку оба.
     *
     * @throws \DomainException нет платежа или переход запрещён
     */
    public function transition(int $id, PaymentStatus $to): void
    {
        $this->db->transaction(function () use ($id, $to): void {
            $row = $this->db->one('SELECT status FROM payments WHERE id = ? FOR UPDATE', [$id]);
            $current = is_string($row['status'] ?? null) ? PaymentStatus::from($row['status']) : throw new \DomainException("Платёж $id не найден");
            $this->db->run('UPDATE payments SET status = ? WHERE id = ?', [$current->transitionTo($to)->value, $id]);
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
            'created_at' => Time::fromDb($str('created_at')),
            'amount' => $int('amount'),
            'currency' => $str('currency'),
            'provider' => $str('provider'),
            'provider_payment_id' => ($row['provider_payment_id'] ?? null) === null ? null : $str('provider_payment_id'),
            'idempotency_key' => $str('idempotency_key'),
            'status' => PaymentStatus::from($str('status')),
        ];
    }
}
