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
            'created_at' => $this->clock->now(),
            'amount' => 2900,
            'currency' => 'RUB',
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
        $id = $this->repo->record($this->session, $this->profile, 39900, 'RUB', 'yookassa', 'yk-1', $key, PaymentStatus::Pending, $this->clock->now());

        $this->repo->transition($id, PaymentStatus::Succeeded);
        self::assertSame(PaymentStatus::Succeeded, $this->repo->findByIdempotencyKey($key)['status'] ?? null);

        try {
            $this->repo->transition($id, PaymentStatus::Canceled);  // повторный webhook с другим статусом
            self::fail('переход из конечного статуса должен быть запрещён');
        } catch (\DomainException) {
            self::assertSame(PaymentStatus::Succeeded, $this->repo->findByIdempotencyKey($key)['status'] ?? null);
        }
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
