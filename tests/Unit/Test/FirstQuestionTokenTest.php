<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Test;

use Iq\Test\FirstQuestionToken;
use Iq\Tests\FrozenClock;
use PHPUnit\Framework\TestCase;

/** Токен первого задания на главной: seed зашифрован, подделка и старые токены не принимаются. */
final class FirstQuestionTokenTest extends TestCase
{
    private const string SECRET = 'unit-secret-0123456789abcdef0123456789abcdef';
    private const int SEED = 7_365_432_109_876_543_210;

    private FrozenClock $clock;
    private FirstQuestionToken $tokens;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-11-22 12:00:00.000');
        $this->tokens = new FirstQuestionToken(self::SECRET, $this->clock);
    }

    public function testRoundTripReturnsTheSeed(): void
    {
        self::assertSame(self::SEED, $this->tokens->open($this->tokens->issue(self::SEED)));
        self::assertSame(0, $this->tokens->open($this->tokens->issue(0)));
        self::assertSame(PHP_INT_MAX, $this->tokens->open($this->tokens->issue(PHP_INT_MAX)));
    }

    public function testTokenIsUrlSafeAndOpaque(): void
    {
        $token = $this->tokens->issue(self::SEED);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{40,120}$/D', $token);
        self::assertStringNotContainsString((string) self::SEED, $token);
        self::assertStringNotContainsString(rtrim(strtr(base64_encode(pack('J', self::SEED)), '+/', '-_'), '='), $token);
        // Случайный nonce: два токена одного seed различаются, по токену не видно, что задания совпадут.
        self::assertNotSame($token, $this->tokens->issue(self::SEED));
    }

    public function testNegativeSeedIsRejectedAtIssue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->tokens->issue(-1);
    }

    public function testTokenLivesTwentyFourHours(): void
    {
        $token = $this->tokens->issue(self::SEED);
        $this->clock->advance('+24 hours');
        self::assertSame(self::SEED, $this->tokens->open($token));
        $this->clock->advance('+1 second');
        self::assertNull($this->tokens->open($token), 'старше суток — устарел');
    }

    public function testTokenFromTheFutureIsRejected(): void
    {
        $token = $this->tokens->issue(self::SEED);
        $this->clock->advance('-10 minutes');
        self::assertNull($this->tokens->open($token));
        $this->clock->advance('+9 minutes');
        self::assertSame(self::SEED, $this->tokens->open($token), 'минута расхождения часов — допустима');
    }

    public function testEveryFlippedByteIsRejected(): void
    {
        $raw = self::decode($this->tokens->issue(self::SEED));
        for ($i = 0; $i < strlen($raw); $i++) {
            $broken = $raw;
            $broken[$i] = chr(ord($broken[$i]) ^ 0x01);
            self::assertNull($this->tokens->open(self::encode($broken)), "байт $i");
        }
    }

    public function testOtherSecretGarbageAndTruncationAreRejected(): void
    {
        $token = $this->tokens->issue(self::SEED);
        $other = new FirstQuestionToken('other-secret-0123456789abcdef0123456789abcdef', $this->clock);
        self::assertNull($other->open($token));
        foreach (['', 'abc', '!!!!', substr($token, 0, -2), $token . 'AA', str_repeat('A', 75), "$token\n"] as $bad) {
            self::assertNull($this->tokens->open($bad), var_export($bad, true));
        }
    }

    public function testKeyIsNotTheBareSecret(): void
    {
        // Ключ выведен с меткой назначения: секретбокс тем же секретом «в лоб» токен не откроет.
        $raw = self::decode($this->tokens->issue(self::SEED));
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        self::assertFalse(sodium_crypto_secretbox_open($box, $nonce, hash('sha256', self::SECRET, true)));
    }

    private static function decode(string $token): string
    {
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        self::assertIsString($raw);
        return $raw;
    }

    private static function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
