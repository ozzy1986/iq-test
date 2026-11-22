<?php

declare(strict_types=1);

namespace Iq\Billing;

use DateTimeImmutable;
use Iq\Infra\Database;
use Iq\Infra\Time;

final readonly class SubscriptionRepository
{
    public function __construct(private Database $db)
    {
    }

    /** $forUpdate — заблокировать строку до конца транзакции (вызывать только внутри неё). */
    public function findByProfile(string $profileId, bool $forUpdate = false): ?Subscription
    {
        $row = $this->db->one(
            'SELECT id, profile_id, plan, status, started_at, current_period_end, canceled_at FROM subscriptions WHERE profile_id = ?'
            . ($forUpdate ? ' FOR UPDATE' : ''),
            [$profileId],
        );
        return $row === null ? null : Subscription::fromRow($row);
    }

    /**
     * Создаёт подписку или возобновляет прежнюю на период из предложения.
     * Один запрос по уникальному profile_id: даже если две первые оплаты как-то разминутся с блокировкой,
     * строк будет одна, а не две.
     */
    public function activate(string $profileId, Offer $offer, DateTimeImmutable $now): Subscription
    {
        $this->db->run(
            "INSERT INTO subscriptions (profile_id, plan, status, started_at, current_period_end, canceled_at)
             VALUES (?, ?, ?, ?, ?, NULL) AS new
             ON DUPLICATE KEY UPDATE plan = new.plan, status = new.status, started_at = new.started_at,
                                     current_period_end = new.current_period_end, canceled_at = NULL",
            [
                $profileId,
                Plan::ID,
                SubscriptionStatus::Active->value,
                Time::toDb($now),
                Time::toDb($now->modify("+{$offer->days} days")),
            ],
        );
        return $this->findByProfile($profileId) ?? throw new \LogicException('Подписка не сохранилась');
    }

    /** Только active → canceled. Возвращает, изменилось ли что-то (повторная отмена — false). */
    public function cancel(string $profileId, DateTimeImmutable $now): bool
    {
        return $this->db->run(
            'UPDATE subscriptions SET status = ?, canceled_at = ? WHERE profile_id = ? AND status = ?',
            [SubscriptionStatus::Canceled->value, Time::toDb($now), $profileId, SubscriptionStatus::Active->value],
        )->rowCount() === 1;
    }
}
