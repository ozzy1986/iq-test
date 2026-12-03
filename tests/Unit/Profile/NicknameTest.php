<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Profile;

use Iq\Infra\Uuid;
use Iq\Profile\Nickname;
use PHPUnit\Framework\TestCase;

/** Имя в лиге и дуэлях: «Вега-417» — выводится из id профиля, не хранится и не вводится человеком. */
final class NicknameTest extends TestCase
{
    public function testSixtyFourDistinctOneWordStarNames(): void
    {
        self::assertCount(64, Nickname::NAMES);
        self::assertSame(Nickname::NAMES, array_values(array_unique(Nickname::NAMES)));
        foreach (Nickname::NAMES as $name) {
            self::assertMatchesRegularExpression('/^[А-ЯЁ][а-яё]{2,11}$/uD', $name);
        }
    }

    /** Название — по первому байту SHA-256("nick|" . id), число 100..999 — по двум следующим. */
    public function testNicknameFollowsTheRule(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $id = Uuid::v4();
            $h = hash('sha256', "nick|$id", true);
            $expected = Nickname::NAMES[ord($h[0]) % 64] . '-' . ((ord($h[1]) << 8 | ord($h[2])) % 900 + 100);
            self::assertSame($expected, Nickname::of($id));
            self::assertSame($expected, Nickname::of($id), 'одно и то же имя при повторе');
        }
    }

    public function testKnownValue(): void
    {
        $h = hash('sha256', 'nick|11111111-1111-4111-8111-111111111111', true);
        self::assertMatchesRegularExpression('/^[А-ЯЁ][а-яё]+-[1-9]\d\d$/uD', Nickname::of('11111111-1111-4111-8111-111111111111'));
        self::assertStringStartsWith(Nickname::NAMES[ord($h[0]) % 64] . '-', Nickname::of('11111111-1111-4111-8111-111111111111'));
    }
}
