<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

use Iq\Infra\Config;

/** Общие правила протокола: Origin, размер тела, Content-Length, JSON, лимиты частоты. */
final class ProtocolTest extends ApiTestCase
{
    private const RATE_LIMITED = 'Слишком много запросов. Попробуйте через минуту.';
    private const TOO_LARGE = 'Слишком большой запрос';

    protected function setUp(): void
    {
        parent::setUp();
        // Лимиты считаются по минутным окнам: на живых часах окно может смениться посреди теста.
        $this->freezeClock();
    }

    public function testUnknownRouteIsJsonWithDetail(): void
    {
        $res = $this->send('GET', '/api/nope');
        self::assertSame(404, $res->status);
        self::assertArrayHasKey('detail', $this->decode($res));
    }

    public function testGetRequestDoesNotNeedAnOriginHeader(): void
    {
        self::assertSame(200, $this->rawRequest('GET', '/api/plan', '', [])->status);
    }

    public function testPostWithoutOriginHeaderIs403(): void
    {
        $body = '{"name":"landing_view"}';
        $res = $this->rawRequest('POST', '/api/events', $body, [
            'content-type' => 'application/json',
            'content-length' => (string) strlen($body),
        ]);
        self::assertSame(403, $res->status);
    }

    public function testBodyLargerThan4096BytesIsRejectedWith413(): void
    {
        $res = $this->send('POST', '/api/events', ['name' => 'landing_view', 'pad' => str_repeat('x', 5000)]);
        $this->assertError($res, 413, self::TOO_LARGE);
    }

    public function testBodyOfExactly4096BytesIsAccepted(): void
    {
        $skeleton = json_encode(['name' => 'landing_view', 'pad' => ''], JSON_THROW_ON_ERROR);
        $pad = str_repeat('x', 4096 - strlen($skeleton));
        $body = json_encode(['name' => 'landing_view', 'pad' => $pad], JSON_THROW_ON_ERROR);
        self::assertSame(4096, strlen($body));

        self::assertSame(204, $this->send('POST', '/api/events', ['name' => 'landing_view', 'pad' => $pad])->status);
    }

    public function testNonNumericContentLengthIs413(): void
    {
        $res = $this->rawRequest('POST', '/api/events', '{"name":"landing_view"}', [
            'origin' => $this->app->get(Config::class)->origin,
            'content-type' => 'application/json',
            'content-length' => 'abc',
        ]);
        $this->assertError($res, 413, self::TOO_LARGE);
    }

    public function testChunkedBodyWithoutContentLengthIs411(): void
    {
        $res = $this->rawRequest('POST', '/api/events', '{"name":"landing_view"}', [
            'origin' => $this->app->get(Config::class)->origin,
            'content-type' => 'application/json',
            'transfer-encoding' => 'chunked',
        ]);
        $this->assertError($res, 411, 'Нужен заголовок Content-Length');
    }

    public function testMalformedJsonIs422WithDetail(): void
    {
        $body = '{"name":';
        $res = $this->rawRequest('POST', '/api/events', $body, [
            'origin' => $this->app->get(Config::class)->origin,
            'content-type' => 'application/json',
            'content-length' => (string) strlen($body),
        ]);
        self::assertSame(422, $res->status);
        self::assertArrayHasKey('detail', $this->decode($res));
    }

    public function testSessionCreationIsLimitedTo12PerMinuteAndTheThirteenthGets429WithRetryAfter(): void
    {
        $ip = '198.51.100.20';
        for ($i = 1; $i <= 12; $i++) {
            self::assertSame(201, $this->send('POST', '/api/sessions', null, $ip)->status, "запрос $i");
        }

        $res = $this->send('POST', '/api/sessions', null, $ip);
        $this->assertError($res, 429, self::RATE_LIMITED);
        // Секунды до конца текущего окна (1..60), как в Python-версии.
        $retry = (int) self::header($res, 'Retry-After');
        self::assertGreaterThanOrEqual(1, $retry);
        self::assertLessThanOrEqual(60, $retry);
        self::assertSame(429, $this->send('POST', '/api/sessions', null, $ip)->status);
    }

    public function testRateLimitIsCountedPerAddress(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->send('POST', '/api/sessions', null, '198.51.100.21');
        }
        self::assertSame(429, $this->send('POST', '/api/sessions', null, '198.51.100.21')->status);
        self::assertSame(201, $this->send('POST', '/api/sessions', null, '198.51.100.22')->status);
    }

    public function testEventsAreLimitedTo60PerMinute(): void
    {
        $ip = '198.51.100.30';
        for ($i = 1; $i <= 60; $i++) {
            self::assertSame(204, $this->send('POST', '/api/events', ['name' => 'landing_view'], $ip)->status, "запрос $i");
        }
        $this->assertError($this->send('POST', '/api/events', ['name' => 'landing_view'], $ip), 429, self::RATE_LIMITED);
    }

    public function testCheckoutIsLimitedTo10PerMinute(): void
    {
        $id = self::idOf($this->createSession());
        $ip = '198.51.100.40';
        for ($i = 1; $i <= 10; $i++) {
            self::assertSame(422, $this->send('POST', "/api/sessions/$id/checkout", ['email' => 'bad'], $ip)->status, "запрос $i");
        }
        $this->assertError($this->send('POST', "/api/sessions/$id/checkout", ['email' => 'bad'], $ip), 429, self::RATE_LIMITED);
    }

    public function testLeadIsLimitedTo10PerMinute(): void
    {
        $id = self::idOf($this->createSession());
        $ip = '198.51.100.50';
        for ($i = 1; $i <= 10; $i++) {
            self::assertSame(422, $this->send('POST', "/api/sessions/$id/lead", ['email' => 'bad'], $ip)->status, "запрос $i");
        }
        $this->assertError($this->send('POST', "/api/sessions/$id/lead", ['email' => 'bad'], $ip), 429, self::RATE_LIMITED);
    }

    public function testAnswersAreLimitedTo240PerMinute(): void
    {
        $ip = '198.51.100.60';
        $id = '00000000-0000-4000-8000-000000000000';
        for ($i = 1; $i <= 240; $i++) {
            self::assertSame(404, $this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 0], $ip)->status, "запрос $i");
        }
        $this->assertError($this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 0], $ip), 429, self::RATE_LIMITED);
    }
}
