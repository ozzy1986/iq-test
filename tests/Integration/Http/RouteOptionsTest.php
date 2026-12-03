<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Http;

use Iq\Http\Router;
use Iq\Infra\Config;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/** Опции маршрутов, от которых зависит безопасность, — по всему реестру, а не по одному маршруту. */
final class RouteOptionsTest extends TestCase
{
    /** Исключение из проверки Origin (CSRF) — только у маршрутов с собственной проверкой секрета. */
    private const array ORIGIN_EXEMPT = [];

    public function testOnlyListedRoutesSkipTheOriginCheck(): void
    {
        $exempt = [];
        foreach (TestApp::boot()->get(Router::class)->routes() as $route) {
            if (array_key_exists('origin', $route->options)) {
                $exempt[] = "{$route->method} {$route->pattern}";
            }
        }
        self::assertSame(self::ORIGIN_EXEMPT, $exempt);
    }

    public function testEveryFeatureOptionNamesAKnownFlag(): void
    {
        foreach (TestApp::boot()->get(Router::class)->routes() as $route) {
            if (array_key_exists('feature', $route->options)) {
                self::assertContains($route->options['feature'], Config::FEATURES, "{$route->method} {$route->pattern}");
            }
        }
        $this->addToAssertionCount(1);
    }
}
