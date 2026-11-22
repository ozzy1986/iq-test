<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Api;

use Iq\Api\CheckoutInput;
use Iq\Http\HttpError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutInputTest extends TestCase
{
    public function testEmailIsTrimmedAndLowercased(): void
    {
        self::assertSame('buyer@example.com', CheckoutInput::email(['email' => " \tBuyer@Example.COM\n"]));
    }

    public function testNonAsciiEmailIsLowercasedToo(): void
    {
        self::assertSame('анна@почта.рф', CheckoutInput::email(['email' => 'Анна@Почта.РФ']));
    }

    public function testLongestAllowedEmailPasses(): void
    {
        $email = str_repeat('a', 248) . '@b.ru';  // 254
        self::assertSame($email, CheckoutInput::email(['email' => $email]));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        yield 'нет поля' => [[]];
        yield 'null' => [['email' => null]];
        yield 'число' => [['email' => 42]];
        yield 'массив' => [['email' => ['a@b.ru']]];
        yield 'пусто' => [['email' => '   ']];
        yield 'без @' => [['email' => 'not-an-email']];
        yield 'без домена' => [['email' => 'a@b']];
        yield 'короткая зона' => [['email' => 'a@b.r']];
        yield 'две @' => [['email' => 'a@b@c.ru']];
        yield 'пробел внутри' => [['email' => 'a b@c.ru']];
        yield 'перевод строки внутри' => [['email' => "a@b.ru\nx@y.ru"]];
        yield 'длиннее 254' => [['email' => str_repeat('a', 250) . '@b.ru']];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalid')]
    public function testInvalidEmailIs422(array $body): void
    {
        try {
            CheckoutInput::email($body);
            self::fail('ожидалась 422');
        } catch (HttpError $e) {
            self::assertSame(422, $e->status);
            self::assertSame('Проверьте адрес почты', $e->detail);
        }
    }
}
