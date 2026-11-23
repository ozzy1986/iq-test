<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

use Iq\Billing\PaymentRepository;
use Iq\Billing\PaymentStatus;
use Iq\Infra\Database;
use Iq\Infra\Uuid;
use Iq\Tests\FrozenClock;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

final class PaymentRepositoryTest extends TestCase
{
    private Database $db;
    private PaymentRepository $repo;
    private FrozenClock $clock;
    private string $profile;
    private string $session;

    protected function setUp(): void
    {
        $app = TestApp::boot();
        $this->db = $app->get(Database::class);
        $this->repo = $app->get(PaymentRepository::class);
        $this->clock = new FrozenClock('2026-11-22 18:00:00.250');
        $this->profile = Uuid::v4();
        $this->session = Fixtures::finishedSession($this->db, $this->profile);
    }

    public function testRecordAndFindByIdempotencyKey(): void
    {
        $key = Uuid::v4();
        $id = $this->repo->record($this->session, $this->profile, 2900, 'RUB', 'mock', null, $key, PaymentStatus::Succeeded, $this->clock->now());

        self::assertGreaterThan(0, $id);
        self::assertNull($this->repo->findByIdempotencyKey(Uuid::v4()));
        self::assertEquals([
            'id' => $id,
            'session_id' => $this->session,
            'profile_id' => $this->profile,
            'email' => null,
            'created_at' => $this->clock->now(),
            'amount' => 2900,
            'currency' => 'RUB',
            'period_days' => null,
            'provider' => 'mock',
            'provider_payment_id' => null,
            'idempotency_key' => $key,
            'status' => PaymentStatus::Succeeded,
        ], $this->repo->findByIdempotencyKey($key));
    }

    public function testSameIdempotencyKeyCannotBeRecordedTwice(): void
    {
        $key = Uuid::v4();
        $this->repo->record($this->session, $this->profile, 2900, 'RUB', 'mock', null, $key, PaymentStatus::Failed, $this->clock->now());
        $this->expectException(\PDOException::class);
        $this->repo->record($this->session, $this->profile, 2900, 'RUB', 'mock', null, $key, PaymentStatus::Succeeded, $this->clock->now());
    }

    public function testTransitionFollowsTheStateMachine(): void
    {
        $key = Uuid::v4();
        $id = $this->repo->record($this->session, $this->profile, 39900, 'RUB', 'yookassa', null, $key, PaymentStatus::Pending, $this->clock->now(), 'anna@example.ru', 30);

        $this->repo->transition($id, PaymentStatus::Succeeded, 'yookassa', 'yk-1');
        $row = $this->repo->findByIdempotencyKey($key);
        self::assertSame(PaymentStatus::Succeeded, $row['status'] ?? null);
        self::assertSame('yk-1', $row['provider_payment_id'] ?? null, 'id платежа у провайдера — из его ответа');
        self::assertSame('anna@example.ru', $row['email'] ?? null);
        self::assertSame(30, $row['period_days'] ?? null);

        try {
            $this->repo->transition($id, PaymentStatus::Canceled);  // повторный webhook с другим статусом
            self::fail('переход из конечного статуса должен быть запрещён');
        } catch (\DomainException) {
            self::assertSame(PaymentStatus::Succeeded, $this->repo->findByIdempotencyKey($key)['status'] ?? null);
        }
    }

    public function testPendingNeedsAPeriod(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->repo->record($this->session, $this->profile, 2900, 'RUB', 'mock', null, Uuid::v4(), PaymentStatus::Pending, $this->clock->now(), 'a@b.ru');
    }

    public function testPendingLookupsAndEmailHasPaid(): void
    {
        $now = $this->clock->now();
        $old = $this->repo->record($this->session, $this->profile, 2900, 'RUB', 'mock', null, Uuid::v4(), PaymentStatus::Pending, $now->modify('-20 minutes'), 'a@b.ru', 7);
        $this->repo->record($this->session, $this->profile, 2900, 'RUB', 'mock', null, Uuid::v4(), PaymentStatus::Pending, $now, 'a@b.ru', 7);

        self::assertSame($old, $this->repo->pendingOfProfile($this->profile)['id'] ?? null);
        self::assertNull($this->repo->pendingOfProfile(Uuid::v4()));
        self::assertSame([$old], array_column($this->repo->pendingBefore($now->modify('-10 minutes'), 10), 'id'));

        self::assertFalse($this->repo->emailHasPaid('a@b.ru'), 'pending — ещё не оплата');
        $this->repo->transition($old, PaymentStatus::Failed);
        self::assertFalse($this->repo->emailHasPaid('a@b.ru'), 'отказ — не оплата');
        $this->repo->record($this->session, $this->profile, 2900, 'RUB', 'mock', null, Uuid::v4(), PaymentStatus::Succeeded, $now, 'a@b.ru', 7);
        self::assertTrue($this->repo->emailHasPaid('a@b.ru'));
        self::assertFalse($this->repo->emailHasPaid('other@b.ru'));
    }

    /** Миграция 002 идемпотентна: повторный прогон (сбой посреди деплоя) не падает и ничего не ломает. */
    public function testPendingPaymentsMigrationCanRunTwice(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 3) . '/app/migrations/002_pending_payments.sql');
        foreach (\Iq\Infra\Migrator::statements($sql) as $statement) {
            $this->db->pdo()->exec($statement);
        }
        $indexes = array_column($this->db->all("SELECT DISTINCT index_name AS i FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'payments'"), 'i');
        self::assertContains('ix_payments_email', $indexes);
        self::assertContains('ix_payments_status', $indexes);
    }

    public function testTransitionOfUnknownPaymentFails(): void
    {
        $this->expectException(\DomainException::class);
        $this->repo->transition(999_999, PaymentStatus::Succeeded);
    }

    public function testRejectsNonPositiveAmountAndBadKey(): void
    {
        try {
            $this->repo->record($this->session, $this->profile, 0, 'RUB', 'mock', null, Uuid::v4(), PaymentStatus::Succeeded, $this->clock->now());
            self::fail('нулевая сумма');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->repo->record($this->session, $this->profile, 2900, 'RUB', 'mock', null, 'not-a-uuid', PaymentStatus::Succeeded, $this->clock->now());
    }
}
