<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

use Iq\Billing\Offer;
use Iq\Container;
use Iq\Billing\SubscriptionRepository;
use Iq\Billing\SubscriptionStatus;
use Iq\Infra\Database;
use Iq\Infra\Uuid;
use Iq\Tests\FrozenClock;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

final class SubscriptionRepositoryTest extends TestCase
{
    private Container $app;
    private Database $db;
    private SubscriptionRepository $repo;
    private FrozenClock $clock;
    private string $profile;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->db = $this->app->get(Database::class);
        $this->repo = $this->app->get(SubscriptionRepository::class);
        $this->clock = new FrozenClock('2026-11-22 18:00:00.250');
        $this->profile = Uuid::v4();
    }

    public function testNoSubscription(): void
    {
        self::assertNull($this->repo->findByProfile($this->profile));
        self::assertFalse($this->repo->cancel($this->profile, $this->clock->now()));
    }

    public function testActivateCreatesThenRenewsTheSameRow(): void
    {
        $now = $this->clock->now();
        $first = $this->repo->activate($this->profile, Offer::for(null), $now);
        self::assertSame(SubscriptionStatus::Active, $first->status);
        self::assertSame('monthly', $first->plan);
        self::assertEquals($now, $first->startedAt);
        self::assertEquals($now->modify('+7 days'), $first->currentPeriodEnd);
        self::assertTrue($first->isTrial());
        self::assertEquals($first, $this->repo->findByProfile($this->profile));

        self::assertTrue($this->repo->cancel($this->profile, $now));
        $this->clock->advance('+10 days');
        $later = $this->clock->now();
        $renewed = $this->repo->activate($this->profile, Offer::for($first), $later);

        self::assertSame($first->id, $renewed->id);
        self::assertSame(SubscriptionStatus::Active, $renewed->status);
        self::assertEquals($later, $renewed->startedAt);
        self::assertEquals($later->modify('+30 days'), $renewed->currentPeriodEnd);
        self::assertNull($renewed->canceledAt);
        self::assertFalse($renewed->isTrial());
        self::assertSame(1, Fixtures::count($this->db, 'subscriptions', $this->profile));
    }

    public function testCancelOnlyChangesActive(): void
    {
        $now = $this->clock->now();
        $this->repo->activate($this->profile, Offer::for(null), $now);

        self::assertTrue($this->repo->cancel($this->profile, $now->modify('+1 hour')));
        self::assertFalse($this->repo->cancel($this->profile, $now->modify('+2 hours')));

        $sub = $this->repo->findByProfile($this->profile);
        self::assertNotNull($sub);
        self::assertSame(SubscriptionStatus::Canceled, $sub->status);
        self::assertEquals($now->modify('+1 hour'), $sub->canceledAt, 'повторная отмена не сдвигает время отмены');
        self::assertEquals($now->modify('+7 days'), $sub->currentPeriodEnd, 'отмена не укорачивает оплаченный период');
    }

    public function testFindForUpdateLocksTheRow(): void
    {
        $this->repo->activate($this->profile, Offer::for(null), $this->clock->now());
        $this->db->transaction(function (): void {
            self::assertNotNull($this->repo->findByProfile($this->profile, forUpdate: true));
            $other = Fixtures::secondConnection($this->app);
            $other->run('SET SESSION innodb_lock_wait_timeout = 1');
            $other->pdo()->beginTransaction();
            try {
                new SubscriptionRepository($other)->findByProfile($this->profile, forUpdate: true);
                self::fail('вторая транзакция не должна получить строку, пока её держит первая');
            } catch (\PDOException $e) {
                self::assertStringContainsString('Lock wait timeout', $e->getMessage());
            } finally {
                $other->pdo()->rollBack();
            }
        });
    }
}
