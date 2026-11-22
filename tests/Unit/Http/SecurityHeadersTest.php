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

    public function testPageCspIsStrictWithoutInlineAllowance(): void
    {
        $csp = (new SecurityHeaders(false))->page(new Response(200, ''))->headers['Content-Security-Policy'];
        self::assertStringContainsString("script-src 'self'", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
    }
}
