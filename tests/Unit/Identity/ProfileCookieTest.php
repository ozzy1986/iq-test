<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Identity;

use Iq\Identity\Identity;
use Iq\Identity\ProfileCookie;
use Iq\Infra\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProfileCookieTest extends TestCase
{
    private const string SECRET = 'unit-secret-0123456789abcdef0123456789abcdef';
    private const string PROFILE = '6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b';

    private function cookie(string $secret = self::SECRET, bool $secure = true): ProfileCookie
    {
        return new ProfileCookie($secret, $secure);
    }

    public function testSignedValueVerifiesBackToTheProfile(): void
    {
        $value = $this->cookie()->sign(self::PROFILE);
        self::assertMatchesRegularExpression('/^' . self::PROFILE . '\.[A-Za-z0-9_-]{43}$/D', $value);
        self::assertSame(self::PROFILE, $this->cookie()->verify($value));
    }

    public function testEveryFreshProfileRoundTrips(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $profile = Uuid::v4();
            self::assertSame($profile, $this->cookie()->verify($this->cookie()->sign($profile)));
        }
    }

    public function testSignatureIsKeyedByPurposeNotByThePlainSecret(): void
    {
        // Подпись cookie не должна совпадать с «просто HMAC секретом»: другие подписи тем же секретом не подойдут.
        $plain = rtrim(strtr(base64_encode(hash_hmac('sha256', self::PROFILE, self::SECRET, true)), '+/', '-_'), '=');
        self::assertNull($this->cookie()->verify(self::PROFILE . '.' . $plain));
    }

    public function testValueSignedWithAnotherSecretIsRejected(): void
    {
        $foreign = $this->cookie('other-secret-0123456789abcdef0123456789abcdef')->sign(self::PROFILE);
        self::assertNull($this->cookie()->verify($foreign));
    }

    public function testSignatureOfOneProfileDoesNotFitAnother(): void
    {
        [, $mac] = explode('.', $this->cookie()->sign(self::PROFILE));
        self::assertNull($this->cookie()->verify(Uuid::v4() . '.' . $mac));
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        $valid = (new ProfileCookie(self::SECRET, true))->sign(self::PROFILE);
        [$uuid, $mac] = explode('.', $valid);
        $flip = static fn (string $s, int $i): string => substr_replace($s, $s[$i] === 'A' ? 'B' : 'A', $i, 1);

        yield 'пусто' => [''];
        yield 'без точки' => [$uuid . $mac];
        yield 'только профиль' => [$uuid];
        yield 'только профиль с точкой' => [$uuid . '.'];
        yield 'только подпись' => ['.' . $mac];
        yield 'две точки' => [$valid . '.' . $mac];
        yield 'подпись изменена (первый символ)' => [$uuid . '.' . $flip($mac, 0)];
        yield 'подпись изменена (последний символ)' => [$uuid . '.' . $flip($mac, 42)];
        yield 'подпись укорочена' => [$uuid . '.' . substr($mac, 0, 42)];
        yield 'подпись удлинена' => [$valid . 'A'];
        yield 'с выравниванием =' => [$valid . '='];
        yield 'символ стандартного base64 (+)' => [$uuid . '.+' . substr($mac, 1)];
        yield 'символ стандартного base64 (/)' => [$uuid . './' . substr($mac, 1)];
        yield 'выравнивание вместо последнего символа' => [$uuid . '.' . substr($mac, 0, 42) . '='];
        yield 'профиль в верхнем регистре' => [strtoupper($uuid) . '.' . $mac];
        yield 'не UUIDv4 (версия 1)' => [substr_replace($uuid, '1', 14, 1) . '.' . $mac];
        yield 'не UUID вовсе' => [str_repeat('a', 36) . '.' . $mac];
        yield 'пробел в конце' => [$valid . ' '];
        yield 'перевод строки в конце' => [$valid . "\n"];
        yield 'пробел в начале' => [' ' . $valid];
    }

    #[DataProvider('malformed')]
    public function testMalformedOrTamperedValueIsRejected(string $value): void
    {
        self::assertNull($this->cookie()->verify($value));
    }

    public function testMissingValueIsNoProfile(): void
    {
        self::assertNull($this->cookie()->verify(null));
    }

    public function testOnlyUuidV4CanBeSigned(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->cookie()->sign('garbage');
    }

    public function testHeaderAttributes(): void
    {
        $header = $this->cookie(secure: true)->header(self::PROFILE);
        $parts = array_map('trim', explode(';', $header));
        self::assertSame($this->cookie()->name() . '=' . $this->cookie()->sign(self::PROFILE), $parts[0]);
        self::assertContains('HttpOnly', $parts);
        self::assertContains('SameSite=Lax', $parts);
        self::assertContains('Path=/', $parts);
        self::assertContains('Max-Age=' . 400 * 86400, $parts);
        self::assertContains('Secure', $parts);
        self::assertStringNotContainsStringIgnoringCase('domain=', $header, 'cookie только для своего хоста');

        $plain = $this->cookie(secure: false)->header(self::PROFILE);
        self::assertNotContains('Secure', array_map('trim', explode(';', $plain)), 'по http браузер не сохранит Secure-cookie');
    }

    public function testNameHasHostPrefixOnlyOverHttps(): void
    {
        self::assertSame('__Host-iq_p', $this->cookie(secure: true)->name());
        self::assertSame('iq_p', $this->cookie(secure: false)->name());
        self::assertStringStartsWith('__Host-iq_p=', $this->cookie(secure: true)->header(self::PROFILE));
        self::assertStringStartsWith('iq_p=', $this->cookie(secure: false)->header(self::PROFILE));
    }

    public function testIdentityOwnsOnlyItsProfile(): void
    {
        $me = new Identity(self::PROFILE);
        self::assertTrue($me->owns(self::PROFILE));
        self::assertFalse($me->owns(Uuid::v4()));
        self::assertFalse($me->issued);
    }
}
