<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Billing;

use Iq\Billing\MockProvider;
use PHPUnit\Framework\TestCase;

final class MockProviderTest extends TestCase
{
    public function testAlwaysSucceedsWithoutCardData(): void
    {
        $charge = new MockProvider()->charge(2900, 'RUB', 'a@b.ru', 'session-id', 'b1c2d3e4-0000-4000-8000-000000000001');
        self::assertSame('mock', $charge->provider);
        self::assertTrue($charge->succeeded);
        self::assertNull($charge->providerPaymentId);
    }
}
