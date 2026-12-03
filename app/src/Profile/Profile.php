<?php

declare(strict_types=1);

namespace Iq\Profile;

use DateTimeImmutable;
use Iq\Infra\Time;

/** Профиль пользователя (одна строка на профиль). Снимок из БД — не меняется, изменения идут через репозиторий. */
final readonly class Profile
{
    public function __construct(
        public string $id,
        public DateTimeImmutable $createdAt,
        public ?string $email,
        public ?DateTimeImmutable $emailVerifiedAt,
        public bool $remindEnabled,
        public ?int $remindMinuteUtc,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: self::str($row['id'] ?? null),
            createdAt: Time::fromDb(self::str($row['created_at'] ?? null)),
            email: ($row['email'] ?? null) === null ? null : self::str($row['email']),
            emailVerifiedAt: ($row['email_verified_at'] ?? null) === null
                ? null
                : Time::fromDb(self::str($row['email_verified_at'])),
            remindEnabled: self::int($row['remind_enabled'] ?? null) === 1,
            remindMinuteUtc: ($row['remind_minute_utc'] ?? null) === null
                ? null
                : self::int($row['remind_minute_utc']),
        );
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : throw new \UnexpectedValueException('profiles: ожидалась строка');
    }

    private static function int(mixed $v): int
    {
        return is_int($v) ? $v : throw new \UnexpectedValueException('profiles: ожидалось целое');
    }
}
