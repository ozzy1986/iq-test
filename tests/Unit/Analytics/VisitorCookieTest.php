<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Analytics;

use Iq\Analytics\VisitorCookie;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VisitorCookieTest extends TestCase
{
    private const string ID = '6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b';

    public function testNameFollowsTheProfileCookieRule(): void
    {
        self::assertSame('__Host-iq_v', (new VisitorCookie(true))->name());
        self::assertSame('iq_v', (new VisitorCookie(false))->name());
    }

    public function testHeaderAttributes(): void
    {
        self::assertSame(
            '__Host-iq_v=' . self::ID . '; Max-Age=34560000; Path=/; HttpOnly; SameSite=Lax; Secure',
            (new VisitorCookie(true))->header(self::ID),
        );
        self::assertSame(
            'iq_v=' . self::ID . '; Max-Age=34560000; Path=/; HttpOnly; SameSite=Lax',
            (new VisitorCookie(false))->header(self::ID),
        );
    }

    public function testReadsAValidUuid(): void
    {
        self::assertSame(self::ID, (new VisitorCookie(true))->read(['__Host-iq_v' => self::ID]));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function invalid(): array
    {
        return [
            'нет cookie' => [[]],
            'другое имя' => [['iq_v' => self::ID]],
            'не uuid' => [['__Host-iq_v' => 'abc']],
            'uuid v1' => [['__Host-iq_v' => '6f1c2b8e-4d3a-1e5f-9a7b-1c2d3e4f5a6b']],
            'верхний регистр' => [['__Host-iq_v' => strtoupper(self::ID)]],
            'хвост' => [['__Host-iq_v' => self::ID . "\n"]],
        ];
    }

    /** @param array<string, string> $cookies */
    #[DataProvider('invalid')]
    public function testInvalidValueIsNoVisitor(array $cookies): void
    {
        self::assertNull((new VisitorCookie(true))->read($cookies));
    }

    public function testRefusesToWriteANonUuid(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new VisitorCookie(true))->header('x; Domain=evil');
    }
}
