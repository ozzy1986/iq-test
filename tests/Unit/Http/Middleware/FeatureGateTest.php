<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Http\Middleware;

use Iq\Http\HttpError;
use Iq\Http\Middleware\FeatureGate;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Route;
use Iq\Infra\Config;
use PHPUnit\Framework\TestCase;

/** Маршрут с опцией ['feature' => флаг] при выключенном флаге неотличим от несуществующего: 404 «Не найдено». */
final class FeatureGateTest extends TestCase
{
    /** @param array<string, bool> $features */
    private function code(array $features, mixed $option): int
    {
        $config = new Config('test', 'https://iq.example', str_repeat('s', 32), ['host' => '', 'port' => 0, 'name' => '', 'user' => '', 'pass' => ''], '/', features: $features);
        $route = new Route('GET', '/x', '#^/x$#D', static fn () => null, $option === null ? [] : ['feature' => $option]);
        try {
            return (new FeatureGate($config))->process(new Request('GET', '/x', []), $route, static fn (): Response => Response::json([]))->status;
        } catch (HttpError $e) {
            self::assertSame('Не найдено', $e->detail);
            return $e->status;
        }
    }

    public function testDisabledFeatureIs404AndEnabledPasses(): void
    {
        self::assertSame(404, $this->code(['club' => false], 'club'));
        self::assertSame(200, $this->code(['club' => true], 'club'));
        self::assertSame(200, $this->code(['club' => false], null), 'маршрут без опции флагом не закрывается');
    }

    public function testUnknownFeatureInRouteIsAProgrammingError(): void
    {
        $this->expectException(\LogicException::class);
        $this->code([], 'clb');
    }
}
