<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Http;

use Iq\Http\Response;
use Iq\Http\SecurityHeaders;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersTest extends TestCase
{
    public function testPermissionsPolicyHasOnlyFeaturesBrowsersKnow(): void
    {
        foreach ([true, false] as $https) {
            $headers = new SecurityHeaders($https);
            foreach ([$headers->page(new Response(200, '')), $headers->api(new Response(200, ''))] as $res) {
                // Неизвестная функция в Permissions-Policy даёт предупреждение в консоли браузера.
                self::assertStringNotContainsString('interest-cohort', $res->headers['Permissions-Policy']);
                self::assertStringContainsString('camera=()', $res->headers['Permissions-Policy']);
            }
        }
    }

    /** Ответы API нельзя подгрузить чужой страницей как ресурс (no-cors) — данные профиля только своему сайту. */
    public function testApiResponsesAreSameOriginResourcesAndNeverCached(): void
    {
        $res = (new SecurityHeaders(true))->api(new Response(200, ''));
        self::assertSame('same-origin', $res->headers['Cross-Origin-Resource-Policy']);
        self::assertSame('no-store', $res->headers['Cache-Control']);
        self::assertSame('nosniff', $res->headers['X-Content-Type-Options']);
        self::assertStringContainsString("frame-ancestors 'none'", $res->headers['Content-Security-Policy']);
        self::assertStringStartsWith('max-age=', $res->headers['Strict-Transport-Security']);
    }

    public function testPageCspIsStrictWithoutInlineAllowance(): void
    {
        $csp = (new SecurityHeaders(false))->page(new Response(200, ''))->headers['Content-Security-Policy'];
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
    }
}
