<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Http\Middleware;

use Iq\Http\HttpError;
use Iq\Http\Middleware\BodyLimit;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BodyLimitTest extends TestCase
{
    /** @param array<string, string> $headers */
    private function send(string $method, array $headers, string $body = ''): Response
    {
        $route = new Route($method, '/x', '#^/x$#D', static fn () => null, []);
        $request = new Request($method, '/x', $headers, $body);
        return (new BodyLimit())->process($request, $route, static fn (): Response => Response::json(['ok' => true]));
    }

    /** @param array<string, string> $headers */
    private function code(string $method, array $headers, string $body = ''): int
    {
        try {
            return $this->send($method, $headers, $body)->status;
        } catch (HttpError $e) {
            return $e->status;
        }
    }

    /** @return array<string, array{string}> */
    public static function writeMethods(): array
    {
        return ['POST' => ['POST'], 'PUT' => ['PUT'], 'PATCH' => ['PATCH']];
    }

    #[DataProvider('writeMethods')]
    public function testTransferEncodingWithoutContentLengthIs411(string $method): void
    {
        try {
            $this->send($method, ['transfer-encoding' => 'chunked']);
            self::fail('ожидали 411');
        } catch (HttpError $e) {
            self::assertSame(411, $e->status);
            self::assertSame('Нужен заголовок Content-Length', $e->detail);
        }
    }

    public function testTransferEncodingWithContentLengthIsAllowedWhenSmall(): void
    {
        self::assertSame(200, $this->code('POST', ['transfer-encoding' => 'chunked', 'content-length' => '2'], '{}'));
    }

    /** @return array<string, array{string}> */
    public static function badLengths(): array
    {
        return ['text' => ['abc'], 'negative' => ['-1'], 'float' => ['1.5'], 'empty' => [''], 'hex' => ['0x10'], 'spaces' => ['1 2'], 'huge' => ['99999999999999999999']];
    }

    #[DataProvider('badLengths')]
    public function testNonNumericContentLengthIs413(string $value): void
    {
        try {
            $this->send('POST', ['content-length' => $value]);
            self::fail('ожидали 413');
        } catch (HttpError $e) {
            self::assertSame(413, $e->status);
            self::assertSame('Слишком большой запрос', $e->detail);
        }
    }

    public function testContentLengthBoundary(): void
    {
        self::assertSame(200, $this->code('POST', ['content-length' => '4096'], str_repeat('a', 4096)));
        self::assertSame(413, $this->code('POST', ['content-length' => '4097'], str_repeat('a', 4097)));
    }

    public function testDeclaredLengthOverLimitIs413EvenWithEmptyBody(): void
    {
        self::assertSame(413, $this->code('POST', ['content-length' => '4097']));
    }

    public function testActualBodyOverLimitIs413DespiteLyingHeader(): void
    {
        self::assertSame(413, $this->code('POST', ['content-length' => '10'], str_repeat('a', 4097)));
    }

    public function testActualBodyExactlyAtLimitPasses(): void
    {
        self::assertSame(200, $this->code('PUT', ['content-length' => '4096'], str_repeat('a', 4096)));
    }

    public function testGetAndDeleteAreNotChecked(): void
    {
        self::assertSame(200, $this->code('GET', ['transfer-encoding' => 'chunked']));
        self::assertSame(200, $this->code('DELETE', ['content-length' => 'abc']));
    }

    public function testPostWithoutBodyAndHeadersPasses(): void
    {
        self::assertSame(200, $this->code('POST', []));
    }

    /** @param array<string, mixed> $options */
    private function codeOnRoute(array $options, string $body): int
    {
        $route = new Route('POST', '/x', '#^/x$#D', static fn () => null, $options);
        $request = new Request('POST', '/x', ['content-length' => (string) strlen($body)], $body);
        try {
            return (new BodyLimit())->process($request, $route, static fn (): Response => Response::json(['ok' => true]))->status;
        } catch (HttpError $e) {
            return $e->status;
        }
    }

    public function testRouteCanRaiseTheLimit(): void
    {
        self::assertSame(200, $this->codeOnRoute(['max_body' => 16384], str_repeat('a', 16384)));
        self::assertSame(413, $this->codeOnRoute(['max_body' => 16384], str_repeat('a', 16385)));
        self::assertSame(413, $this->codeOnRoute([], str_repeat('a', 4097)), 'без опции — общие 4 КБ');
    }

    public function testRouteLimitIsCheckedAgainstTheActualBodyToo(): void
    {
        $route = new Route('POST', '/x', '#^/x$#D', static fn () => null, ['max_body' => 100]);
        $this->expectException(HttpError::class);
        (new BodyLimit())->process(new Request('POST', '/x', ['content-length' => '10'], str_repeat('a', 101)), $route, static fn (): Response => Response::noContent());
    }

    public function testInvalidRouteLimitIsAProgrammingError(): void
    {
        $this->expectException(\LogicException::class);
        $this->codeOnRoute(['max_body' => '16384'], '{}');
    }
}
