<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Billing;

use Iq\Billing\PaymentStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentStatusTest extends TestCase
{
    /** @return iterable<string, array{PaymentStatus, PaymentStatus, bool}> */
    public static function transitions(): iterable
    {
        foreach (PaymentStatus::cases() as $from) {
            foreach (PaymentStatus::cases() as $to) {
                $allowed = $from === PaymentStatus::Pending && $to !== PaymentStatus::Pending;
                yield "{$from->value} → {$to->value}" => [$from, $to, $allowed];
            }
        }
    }

    #[DataProvider('transitions')]
    public function testOnlyPendingMovesToAFinalStatus(PaymentStatus $from, PaymentStatus $to, bool $allowed): void
    {
        self::assertSame($allowed, $from->canTransitionTo($to));
        if (!$allowed) {
            $this->expectException(\DomainException::class);
        }
        self::assertSame($to, $from->transitionTo($to));
    }

    public function testFinalStatuses(): void
    {
        self::assertFalse(PaymentStatus::Pending->isFinal());
        self::assertTrue(PaymentStatus::Succeeded->isFinal());
        self::assertTrue(PaymentStatus::Failed->isFinal());
        self::assertTrue(PaymentStatus::Canceled->isFinal());
    }
}
