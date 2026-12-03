<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Profile;

use DateTimeImmutable;
use Iq\Infra\Database;
use Iq\Profile\ProfileRepository;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

final class ProfileRepositoryTest extends TestCase
{
    private const string P = '11111111-1111-4111-8111-111111111111';
    private const string Q = '22222222-2222-4222-8222-222222222222';

    private ProfileRepository $repo;
    private Database $db;

    protected function setUp(): void
    {
        $app = TestApp::boot();
        $this->db = $app->get(Database::class);
        $this->repo = new ProfileRepository($this->db);
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time);
    }

    public function testEnsureCreatesOnceAndKeepsTheFirstCreatedAt(): void
    {
        self::assertNull($this->repo->find(self::P));
        $this->repo->ensure(self::P, self::at('2026-12-03T10:00:00.123Z'));
        $this->repo->ensure(self::P, self::at('2026-12-04T10:00:00Z'));
        $p = $this->repo->find(self::P);
        self::assertNotNull($p);
        self::assertSame(self::P, $p->id);
        self::assertSame('2026-12-03T10:00:00.123+00:00', $p->createdAt->format('Y-m-d\TH:i:s.vP'));
        self::assertNull($p->email);
        self::assertNull($p->emailVerifiedAt);
        self::assertTrue($p->remindEnabled);
        self::assertNull($p->remindMinuteUtc);
        self::assertSame(1, $this->db->one('SELECT COUNT(*) AS n FROM profiles')['n'] ?? null);
    }

    public function testSetEmailAndFindByEmail(): void
    {
        $this->repo->ensure(self::P, self::at('2026-12-03T10:00:00Z'));
        self::assertTrue($this->repo->setEmail(self::P, 'a@b.ru', self::at('2026-12-03T11:00:00Z')));
        $p = $this->repo->findByEmail('a@b.ru');
        self::assertNotNull($p);
        self::assertSame(self::P, $p->id);
        self::assertSame('a@b.ru', $p->email);
        self::assertSame('2026-12-03T11:00:00.000+00:00', $p->emailVerifiedAt?->format('Y-m-d\TH:i:s.vP'));
        self::assertNull($this->repo->findByEmail('c@d.ru'));
    }

    /** Почта уникальна: занятая другим профилем не записывается, исключения нет. */
    public function testEmailTakenByAnotherProfileIsRefused(): void
    {
        $this->repo->ensure(self::P, self::at('2026-12-03T10:00:00Z'));
        $this->repo->ensure(self::Q, self::at('2026-12-03T10:00:00Z'));
        self::assertTrue($this->repo->setEmail(self::P, 'a@b.ru', null));
        self::assertFalse($this->repo->setEmail(self::Q, 'a@b.ru', null));
        self::assertNull($this->repo->find(self::Q)?->email);
    }

    /** onlyIfEmpty: почта из оплаты не перезаписывает уже сохранённую. */
    public function testOnlyIfEmptyKeepsAnExistingEmail(): void
    {
        $this->repo->ensure(self::P, self::at('2026-12-03T10:00:00Z'));
        self::assertTrue($this->repo->setEmail(self::P, 'a@b.ru', null, onlyIfEmpty: true));
        self::assertFalse($this->repo->setEmail(self::P, 'x@y.ru', null, onlyIfEmpty: true));
        $p = $this->repo->find(self::P);
        self::assertNotNull($p);
        self::assertSame('a@b.ru', $p->email);
        self::assertNull($p->emailVerifiedAt, 'без подтверждения verified_at не ставится');
    }

    /** Повторная запись той же почты подтверждает её, но не сбрасывает уже стоящее подтверждение. */
    public function testVerifyingKeepsTheFirstVerificationTime(): void
    {
        $this->repo->ensure(self::P, self::at('2026-12-03T10:00:00Z'));
        $this->repo->setEmail(self::P, 'a@b.ru', null);
        $this->repo->setEmail(self::P, 'a@b.ru', self::at('2026-12-03T12:00:00Z'));
        $this->repo->setEmail(self::P, 'a@b.ru', self::at('2026-12-05T12:00:00Z'));
        $this->repo->setEmail(self::P, 'a@b.ru', null);
        self::assertSame('2026-12-03T12:00:00.000+00:00', $this->repo->find(self::P)?->emailVerifiedAt?->format('Y-m-d\TH:i:s.vP'));
    }

    public function testChangingEmailDropsTheVerification(): void
    {
        $this->repo->ensure(self::P, self::at('2026-12-03T10:00:00Z'));
        $this->repo->setEmail(self::P, 'a@b.ru', self::at('2026-12-03T12:00:00Z'));
        self::assertTrue($this->repo->setEmail(self::P, 'new@b.ru', null));
        $p = $this->repo->find(self::P);
        self::assertNotNull($p);
        self::assertSame('new@b.ru', $p->email);
        self::assertNull($p->emailVerifiedAt);
    }

    public function testSetEmailOfMissingProfileIsFalse(): void
    {
        self::assertFalse($this->repo->setEmail(self::P, 'a@b.ru', null));
    }

    public function testDelete(): void
    {
        $this->repo->ensure(self::P, self::at('2026-12-03T10:00:00Z'));
        $this->repo->ensure(self::Q, self::at('2026-12-03T10:00:00Z'));
        $this->repo->delete(self::P);
        self::assertNull($this->repo->find(self::P));
        self::assertNotNull($this->repo->find(self::Q));
    }

    public function testFindForUpdateInsideTransaction(): void
    {
        $this->repo->ensure(self::P, self::at('2026-12-03T10:00:00Z'));
        $id = $this->db->transaction(fn () => $this->repo->find(self::P, forUpdate: true)?->id);
        self::assertSame(self::P, $id);
    }
}
