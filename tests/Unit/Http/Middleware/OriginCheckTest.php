<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Http\Middleware;

use Iq\Http\HttpError;
use Iq\Http\Middleware\OriginCheck;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Route;
use Iq\Infra\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OriginCheckTest extends TestCase
{
    private const string ORIGIN = 'https://iq.example';

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $options опции маршрута
     */
    private function code(string $method, array $headers, array $options = []): int
    {
        $config = new Config('test', self::ORIGIN, str_repeat('s', 32), ['host' => '', 'port' => 0, 'name' => '', 'user' => '', 'pass' => ''], '/');
        $route = new Route($method, '/x', '#^/x$#D', static fn () => null, $options);
        try {
            return (new OriginCheck($config))
                ->process(new Request($method, '/x', $headers), $route, static fn (): Response => Response::json([]))
                ->status;
        } catch (HttpError $e) {
            self::assertSame('Запрос отклонён', $e->detail);
            return $e->status;
        }
    }

    /** @return array<string, array{string}> */
    public static function unsafeMethods(): array
    {
        return ['POST' => ['POST'], 'PUT' => ['PUT'], 'PATCH' => ['PATCH'], 'DELETE' => ['DELETE']];
    }

    #[DataProvider('unsafeMethods')]
    public function testCorrectOriginPasses(string $method): void
    {
        self::assertSame(200, $this->code($method, ['origin' => self::ORIGIN]));
    }

    #[DataProvider('unsafeMethods')]
    public function testMissingOriginIs403(string $method): void
    {
        self::assertSame(403, $this->code($method, []));
    }

    #[DataProvider('unsafeMethods')]
    public function testWrongOriginIs403(string $method): void
    {
        self::assertSame(403, $this->code($method, ['origin' => 'https://evil.example']));
    }

    public function testOriginMustMatchExactly(): void
    {
        foreach (['https://iq.example/', 'http://iq.example', 'https://iq.example:444', 'https://IQ.example', 'https://iq.example.evil.com', 'null', ''] as $origin) {
            self::assertSame(403, $this->code('POST', ['origin' => $origin]), $origin);
        }
    }

    public function testGetIsNotChecked(): void
    {
        self::assertSame(200, $this->code('GET', []));
        self::assertSame(200, $this->code('GET', ['origin' => 'https://evil.example']));
    }

    /** Вебхук Telegram приходит без нашего Origin: маршрут отключает проверку явно и проверяет свой секрет сам. */
    public function testRouteMayOptOutOnlyWithLiteralFalse(): void
    {
        self::assertSame(200, $this->code('POST', [], ['origin' => false]));
        self::assertSame(200, $this->code('POST', ['origin' => 'https://evil.example'], ['origin' => false]));
        foreach ([true, 0, '', null, 'false', []] as $value) {
            self::assertSame(403, $this->code('POST', [], ['origin' => $value]), var_export($value, true));
        }
    }
}
