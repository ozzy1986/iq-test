<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Http;

use Iq\Http\HttpError;
use Iq\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    public function testMatchesStaticAndParametrisedRoutes(): void
    {
        $r = new Router();
        $r->get('/api/health', static fn () => 'health');
        $r->put('/api/sessions/{id}/answers/{qid}', static fn () => 'answer');

        [$route, $params] = $r->match('PUT', '/api/sessions/abc/answers/q7');
        self::assertSame('/api/sessions/{id}/answers/{qid}', $route->pattern);
        self::assertSame(['id' => 'abc', 'qid' => 'q7'], $params);

        [$route, $params] = $r->match('GET', '/api/health');
        self::assertSame([], $params);
    }

    public function testParameterDoesNotCrossSlash(): void
    {
        $r = new Router();
        $r->get('/api/sessions/{id}', static fn () => null);
        $this->expectExceptionObject(HttpError::notFound());
        $r->match('GET', '/api/sessions/a/b');
    }

    public function testUnknownPathIs404(): void
    {
        $this->expectException(HttpError::class);
        $this->expectExceptionCode(404);
        (new Router())->match('GET', '/api/nope');
    }

    public function testWrongMethodIs405WithAllowHeader(): void
    {
        $r = new Router();
        $r->post('/api/sessions', static fn () => null);
        try {
            $r->match('GET', '/api/sessions');
            self::fail('ожидался 405');
        } catch (HttpError $e) {
            self::assertSame(405, $e->status);
            self::assertSame(['Allow' => 'POST'], $e->headers);
        }
    }

    public function testRegexMetacharactersInPatternAreLiteral(): void
    {
        $r = new Router();
        $r->get('/api/a.b', static fn () => null);
        $this->expectException(HttpError::class);
        $r->match('GET', '/api/aXb');
    }
}
