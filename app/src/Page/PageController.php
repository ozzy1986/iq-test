<?php

declare(strict_types=1);

namespace Iq\Page;

use Iq\Analytics\UserAgent;
use Iq\Analytics\VisitorCookie;
use Iq\Experiments\Assigner;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\SecurityHeaders;
use Iq\Infra\Logger;
use Iq\Infra\Uuid;

/**
 * HTML-страница приложения (public_html/index.php). Шаблон собирает Vite в app/views/app.html; здесь он отдаётся
 * с заголовками безопасности, cookie посетителя (если её нет) и вариантами A/B в одном meta-теге:
 * inline-скрипты запрещены CSP, meta — нет. Больше в шаблон ничего не вставляется.
 */
final readonly class PageController
{
    public function __construct(
        private string $templatePath,
        private VisitorCookie $cookie,
        private Assigner $assigner,
        private SecurityHeaders $headers,
        private Logger $logger,
    ) {
    }

    public function handle(Request $request): Response
    {
        $template = is_file($this->templatePath) ? file_get_contents($this->templatePath) : false;
        if ($template === false) {
            return $this->headers->page(new Response(503, 'Сайт обновляется. Обновите страницу через минуту.', ['Content-Type' => 'text/plain; charset=utf-8']));
        }

        if (self::isAdminPath($request->path)) {
            // Админка — не посетитель: ни cookie, ни назначения варианта (иначе владелец попал бы в эксперименты и
            // воронку), и страница закрыта от индексации и заголовком, и тегом.
            $html = self::inject($template, []);
            $at = stripos($html, '</head>');
            $html = $at === false ? $html : substr($html, 0, $at) . '<meta name="robots" content="noindex">' . substr($html, $at);
            return $this->headers->page((new Response(200, $html, ['Content-Type' => 'text/html; charset=utf-8']))->withHeader('X-Robots-Tag', 'noindex'));
        }

        $visitorId = $this->cookie->read($request->cookies);
        $issued = $visitorId === null;
        $visitorId ??= Uuid::v4();

        $response = new Response(200, self::inject($template, $this->variants($visitorId, $request, $issued)), ['Content-Type' => 'text/html; charset=utf-8']);
        if ($issued) {
            $response = $response->withHeader('Set-Cookie', $this->cookie->header($visitorId));
        }
        return $this->headers->page($response);
    }

    /** /admin и всё под ним — один экран SPA (код админки грузится отдельным чанком). */
    private static function isAdminPath(string $path): bool
    {
        return $path === '/admin' || str_starts_with($path, '/admin/');
    }

    /**
     * Сбой базы не должен ронять страницу: тогда варианты — по хэшу, без записи первого показа.
     *
     * @return array<string, string>
     */
    private function variants(string $visitorId, Request $request, bool $issued): array
    {
        $persist = !UserAgent::isBot($request->header('user-agent'));
        try {
            return $this->assigner->assign($visitorId, $persist, $issued);
        } catch (\PDOException $e) {
            $this->logger->error('experiments', ['error' => $e->getMessage()]);
            return $this->assigner->assign($visitorId, false, $issued);
        }
    }

    /** @param array<string, string> $variants */
    public static function inject(string $html, array $variants): string
    {
        $pairs = [];
        foreach ($variants as $key => $variant) {
            $pairs[] = $key . '=' . $variant;
        }
        $meta = '<meta name="iq-exp" content="' . htmlspecialchars(implode(';', $pairs), ENT_QUOTES | ENT_HTML5) . '">';
        $at = stripos($html, '</head>');
        return $at === false ? $html : substr($html, 0, $at) . $meta . substr($html, $at);
    }
}
