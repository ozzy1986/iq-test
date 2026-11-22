<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Test;

use Iq\Http\HttpError;
use Iq\Test\Email;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailTest extends TestCase
{
    public function testTrimsAndLowercases(): void
    {
        self::assertSame('lead@b.ru', Email::normalize('  Lead@B.RU '));
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalid(): iterable
    {
        yield 'без @' => ['bad'];
        yield 'короткая зона' => ['a@b.c'];
        yield 'пробел внутри' => ['a b@c.ru'];
        yield 'пусто' => ['   '];
        yield 'длиннее 254' => [str_repeat('a', 250) . '@b.ru'];
        yield 'не строка' => [42];
        yield 'null' => [null];
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalid(mixed $value): void
    {
        try {
            Email::normalize($value);
            self::fail('Ожидался HttpError');
        } catch (HttpError $e) {
            self::assertSame(422, $e->status);
            self::assertSame('Проверьте адрес почты', $e->detail);
        }
    }
}
