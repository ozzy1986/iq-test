<?php

declare(strict_types=1);

namespace Iq\Profile;

use DateTimeImmutable;
use Iq\Infra\Database;
use Iq\Infra\Time;
use PDOException;

final readonly class ProfileRepository
{
    private const string COLUMNS = 'id, created_at, email, email_verified_at, remind_enabled, remind_minute_utc';

    public function __construct(private Database $db)
    {
    }

    /** Строка профиля, если её ещё нет (INSERT IGNORE); created_at = $now. */
    public function ensure(string $id, DateTimeImmutable $now): void
    {
        $this->db->run(
            'INSERT IGNORE INTO profiles (id, created_at) VALUES (?, ?)',
            [$id, Time::toDb($now)],
        );
    }

    /** $forUpdate — заблокировать строку до конца транзакции (вызывать только внутри неё). */
    public function find(string $id, bool $forUpdate = false): ?Profile
    {
        $row = $this->db->one(
            'SELECT ' . self::COLUMNS . ' FROM profiles WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''),
            [$id],
        );
        return $row === null ? null : Profile::fromRow($row);
    }

    public function findByEmail(string $email): ?Profile
    {
        $row = $this->db->one(
            'SELECT ' . self::COLUMNS . ' FROM profiles WHERE email = ?',
            [$email],
        );
        return $row === null ? null : Profile::fromRow($row);
    }

    /**
     * Записывает почту профилю. true — в строке теперь эта почта; false — профиля нет, почта занята другим профилем
     * или ($onlyIfEmpty) у профиля уже другая почта.
     *
     * Одним UPDATE: MySQL присваивает слева направо, поэтому подтверждение сравнивается со старой почтой
     * до того, как поле email поменяется. Та же почта — подтверждение не сбрасывается (COALESCE),
     * другая — подтверждение заменяется на переданное (в том числе NULL).
     */
    public function setEmail(string $id, string $email, ?DateTimeImmutable $verifiedAt, bool $onlyIfEmpty = false): bool
    {
        $verified = $verifiedAt === null ? null : Time::toDb($verifiedAt);
        $sql = 'UPDATE profiles SET email_verified_at = IF(email <=> ?, COALESCE(email_verified_at, ?), ?), email = ? WHERE id = ?';
        $params = [$email, $verified, $verified, $email, $id];
        if ($onlyIfEmpty) {
            $sql .= ' AND (email IS NULL OR email = ?)';
            $params[] = $email;
        }

        try {
            $this->db->run($sql, $params);
        } catch (PDOException $e) {
            // 23000 — нарушение уникальности: почта уже у другого профиля. Остальные ошибки — не наши.
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            return false;
        }
        return $this->find($id)?->email === $email;
    }

    public function delete(string $id): void
    {
        $this->db->run('DELETE FROM profiles WHERE id = ?', [$id]);
    }
}
