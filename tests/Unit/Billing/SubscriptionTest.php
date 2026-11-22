<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Billing;

use DateTimeImmutable;
use DateTimeZone;
use Iq\Billing\Subscription;
use Iq\Billing\SubscriptionStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubscriptionTest extends TestCase
{
    private static function at(string $t): DateTimeImmutable
    {
        return new DateTimeImmutable($t, new DateTimeZone('UTC'));
    }

    private static function sub(string $start, string $end, SubscriptionStatus $status = SubscriptionStatus::Active, ?string $canceled = null): Subscription
    {
        return new Subscription(7, 'b1c2d3e4-0000-4000-8000-000000000001', 'monthly', $status, self::at($start), self::at($end), $canceled === null ? null : self::at($canceled));
    }

    public function testAccessUntilPeriodEndExclusive(): void
    {
        $sub = self::sub('2026-11-01 10:00:00', '2026-11-08 10:00:00');
        self::assertTrue($sub->hasAccess(self::at('2026-11-08 09:59:59.999')));
        self::assertFalse($sub->hasAccess(self::at('2026-11-08 10:00:00')));
        self::assertFalse($sub->hasAccess(self::at('2026-12-01 00:00:00')));
    }

    public function testCanceledSubscriptionKeepsAccessUntilPeriodEnd(): void
    {
        $sub = self::sub('2026-11-01 10:00:00', '2026-12-01 10:00:00', SubscriptionStatus::Canceled, '2026-11-02 10:00:00');
        self::assertTrue($sub->hasAccess(self::at('2026-11-30 10:00:00')));
        self::assertFalse($sub->hasAccess(self::at('2026-12-01 10:00:01')));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function trialBoundaries(): iterable
    {
        yield '7 дней — пробный' => ['2026-11-08 10:00:00', true];
        yield 'без 1 мс 8 дней — пробный' => ['2026-11-09 09:59:59.999', true];
        yield 'ровно 8 дней — уже нет' => ['2026-11-09 10:00:00', false];
        yield '30 дней — полный' => ['2026-12-01 10:00:00', false];
    }

    #[DataProvider('trialBoundaries')]
    public function testIsTrialBoundary(string $end, bool $trial): void
    {
        self::assertSame($trial, self::sub('2026-11-01 10:00:00', $end)->isTrial());
    }

    public function testToArrayMatchesApiSubscription(): void
    {
        $sub = self::sub('2026-11-22 18:00:00.123', '2026-11-29 18:00:00.123', SubscriptionStatus::Canceled, '2026-11-23 00:00:00');
        self::assertSame([
            'trial' => true,
            'plan' => 'monthly',
            'status' => 'canceled',
            'started_at' => '2026-11-22T18:00:00.123000+00:00',
            'current_period_end' => '2026-11-29T18:00:00.123000+00:00',
            'active' => true,
        ], $sub->toArray(self::at('2026-11-25 00:00:00')));
        self::assertFalse($sub->toArray(self::at('2026-11-30 00:00:00'))['active']);
    }

    public function testFromDbRow(): void
    {
        $sub = Subscription::fromRow([
            'id' => 3, 'profile_id' => 'p1', 'plan' => 'monthly', 'status' => 'active',
            'started_at' => '2026-11-22 18:00:00.500', 'current_period_end' => '2026-12-22 18:00:00.500', 'canceled_at' => null,
        ]);
        self::assertSame(3, $sub->id);
        self::assertSame('p1', $sub->profileId);
        self::assertSame(SubscriptionStatus::Active, $sub->status);
        self::assertEquals(self::at('2026-12-22 18:00:00.500'), $sub->currentPeriodEnd);
        self::assertNull($sub->canceledAt);
    }

    public function testFromRowRejectsUnknownStatus(): void
    {
        $this->expectException(\ValueError::class);
        Subscription::fromRow([
            'id' => 3, 'profile_id' => 'p1', 'plan' => 'monthly', 'status' => 'paused',
            'started_at' => '2026-11-22 18:00:00.500', 'current_period_end' => '2026-12-22 18:00:00.500', 'canceled_at' => null,
        ]);
    }
}
