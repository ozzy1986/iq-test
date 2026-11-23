<?php

declare(strict_types=1);

namespace Iq\Http;

/**
 * Заголовки безопасности — единственное место, где они задаются. Статику отдаёт nginx хостинга,
 * и .htaccess на неё не действует, поэтому HTML и API отдаются через PHP и получают заголовки здесь.
 */
final readonly class SecurityHeaders
{
    private const array COMMON = [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()', // interest-cohort убран: Chrome его не знает и пишет предупреждение в консоль
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'X-Frame-Options' => 'DENY',
    ];

    /** Заголовки API, которые маршрут может задать сам (по умолчанию — закрытые). */
    private const array ROUTE_MAY_OVERRIDE = ['Cache-Control', 'Cross-Origin-Resource-Policy'];

    public function __construct(private bool $https)
    {
    }

    /** Ответы API: не кэшировать, не исполнять, не встраивать. */
    public function api(Response $response): Response
    {
        $headers = self::COMMON + $this->hsts() + [
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
            // Чужая страница не подгрузит ответ API как ресурс (img/script no-cors) даже с cookie посетителя.
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'X-Robots-Tag' => 'noindex',
        ];
        foreach ($headers as $name => $value) {
            // Публичная картинка превью (/api/share/*.png) сама задаёт кэш и разрешает встраивание на чужих сайтах.
            if (in_array($name, self::ROUTE_MAY_OVERRIDE, true) && isset($response->headers[$name])) {
                continue;
            }
            $response = $response->withHeader($name, $value);
        }
        return $response;
    }

    /** HTML-страницы: строгий CSP без inline-скриптов. */
    public function page(Response $response): Response
    {
        $csp = implode('; ', [
            "default-src 'self'",
            "script-src 'self'",
            "style-src 'self'",
            "img-src 'self' data: blob:",
            "font-src 'self'",
            "connect-src 'self'",
            "manifest-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]) . ($this->https ? '; upgrade-insecure-requests' : '');
        $headers = self::COMMON + $this->hsts() + [
            'Content-Security-Policy' => $csp,
            'Cache-Control' => 'no-cache',
        ];
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
        return $response;
    }

    /** @return array<string, string> */
    private function hsts(): array
    {
        return $this->https ? ['Strict-Transport-Security' => 'max-age=31536000; includeSubDomains'] : [];
    }
}
