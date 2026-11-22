<?php

declare(strict_types=1);

namespace Iq\Billing;

use DateTimeImmutable;
use Iq\Infra\Time;

/** Подписка профиля (одна строка на профиль). Снимок из БД — не меняется, изменения идут через репозиторий. */
final readonly class Subscription
{
    public function __construct(
        public int $id,
        public string $profileId,
        public string $plan,
        public SubscriptionStatus $status,
        public DateTimeImmutable $startedAt,
        public DateTimeImmutable $currentPeriodEnd,
        public ?DateTimeImmutable $canceledAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: self::int($row['id'] ?? null),
            profileId: self::str($row['profile_id'] ?? null),
            plan: self::str($row['plan'] ?? null),
            status: SubscriptionStatus::from(self::str($row['status'] ?? null)),
            startedAt: Time::fromDb(self::str($row['started_at'] ?? null)),
            currentPeriodEnd: Time::fromDb(self::str($row['current_period_end'] ?? null)),
            canceledAt: ($row['canceled_at'] ?? null) === null ? null : Time::fromDb(self::str($row['canceled_at'])),
        );
    }

    /** Доступ открыт до конца оплаченного периода, даже если подписку уже отменили. */
    public function hasAccess(DateTimeImmutable $now): bool
    {
        return $this->currentPeriodEnd > $now;
    }

    /** Период короче «пробные дни + 1 день» — значит, это пробный (как в Python: TRIAL_MARK). */
    public function isTrial(): bool
    {
        return $this->currentPeriodEnd < $this->startedAt->modify('+' . (Plan::TRIAL_DAYS + 1) . ' days');
    }

    /** @return array{trial: bool, plan: string, status: string, started_at: string, current_period_end: string, active: bool} */
    public function toArray(DateTimeImmutable $now): array
    {
        return [
            'trial' => $this->isTrial(),
            'plan' => $this->plan,
            'status' => $this->status->value,
            'started_at' => Time::toIso($this->startedAt),
            'current_period_end' => Time::toIso($this->currentPeriodEnd),
            'active' => $this->hasAccess($now),
        ];
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : throw new \UnexpectedValueException('subscriptions: ожидалась строка');
    }

    private static function int(mixed $v): int
    {
        return is_int($v) ? $v : throw new \UnexpectedValueException('subscriptions: ожидалось целое');
    }
}
