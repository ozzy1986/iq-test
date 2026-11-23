<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Page;

use Iq\Analytics\VisitorCookie;
use Iq\Container;
use Iq\Experiments\Assigner;
use Iq\Experiments\Registry;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\SecurityHeaders;
use Iq\Infra\Clock;
use Iq\Infra\Config;
use Iq\Infra\Database;
use Iq\Infra\Logger;
use Iq\Infra\Migrator;
use Iq\Page\PageController;
use Iq\Tests\FrozenClock;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/** Страница приложения (public_html/index.php): шаблон, cookie посетителя, meta с вариантами A/B. */
final class PageControllerTest extends TestCase
{
    private const string VISITOR = '6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b';
    private const string UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const string TEMPLATE = "<!doctype html>\n<html lang=\"ru\"><head><meta charset=\"UTF-8\"><title>IQ</title></head><body><div id=\"root\"></div></body></html>";

    private Container $app;
    private string $template;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->app->instance(Clock::class, new FrozenClock('2026-11-22 12:00:00.000'));
        $this->template = (string) tempnam(sys_get_temp_dir(), 'iqtpl');
        file_put_contents($this->template, self::TEMPLATE);
    }

    protected function tearDown(): void
    {
        @unlink($this->template);
    }

    private function controller(?Registry $registry = null, ?string $template = null): PageController
    {
        $assigner = new Assigner($registry ?? new Registry(), $this->app->get(Database::class), $this->app->get(Clock::class));
        return new PageController(
            $template ?? $this->template,
            $this->app->get(VisitorCookie::class),
            $assigner,
            $this->app->get(SecurityHeaders::class),
            $this->app->get(Logger::class),
        );
    }

    /** @param array<string, string> $cookies */
    private function get(array $cookies = [], string $ua = self::UA, ?PageController $controller = null): Response
    {
        return ($controller ?? $this->controller())->handle(new Request('GET', '/', ['user-agent' => $ua], cookies: $cookies));
    }

    private function cookieName(): string
    {
        return $this->app->get(VisitorCookie::class)->name();
    }

    /** @return list<array<string, mixed>> */
    private function assignments(): array
    {
        return $this->app->get(Database::class)->all('SELECT visitor_id, experiment, variant, assigned_at FROM experiment_assignments ORDER BY visitor_id');
    }

    private static function meta(Response $res): string
    {
        self::assertSame(1, preg_match_all('/<meta name="iq-exp" content="([^"]*)">/', $res->body, $m), 'ровно один meta-тег');
        return $m[1][0];
    }

    public function testNewVisitorGetsACookieAndAnAssignment(): void
    {
        $res = $this->get();
        self::assertSame(200, $res->status);
        self::assertSame('text/html; charset=utf-8', $res->headers['Content-Type']);

        $cookie = $res->headers['Set-Cookie'] ?? '';
        self::assertMatchesRegularExpression('/^__Host-iq_v=([0-9a-f-]{36}); Max-Age=34560000; Path=\/; HttpOnly; SameSite=Lax; Secure$/D', $cookie);
        $visitor = substr($cookie, strlen('__Host-iq_v='), 36);

        $expected = Assigner::variant('smoke', $visitor, ['a' => 50, 'b' => 50]);
        self::assertSame("smoke=$expected", self::meta($res));
        self::assertSame([['visitor_id' => $visitor, 'experiment' => 'smoke', 'variant' => $expected, 'assigned_at' => '2026-11-22 12:00:00.000']], $this->assignments());
    }

    public function testMetaIsInsertedRightBeforeTheEndOfHeadAndNothingElseChanges(): void
    {
        $res = $this->get([$this->cookieName() => self::VISITOR]);
        $meta = '<meta name="iq-exp" content="' . self::meta($res) . '">';
        self::assertSame(str_replace('</head>', $meta . '</head>', self::TEMPLATE), $res->body);
    }

    public function testAdminPagesIssueNoVisitorCookieAndNoAssignmentAndAreNoindex(): void
    {
        foreach (['/admin', '/admin/', '/admin/questions'] as $path) {
            $res = $this->controller()->handle(new Request('GET', $path, ['user-agent' => self::UA]));
            self::assertSame(200, $res->status, $path);
            self::assertArrayNotHasKey('Set-Cookie', $res->headers, "$path: посетителем админ не становится");
            self::assertSame('noindex', $res->headers['X-Robots-Tag'] ?? null, $path);
            self::assertStringContainsString("script-src 'self'", $res->headers['Content-Security-Policy'] ?? '');
            self::assertStringContainsString('<meta name="robots" content="noindex">', $res->body);
        }
        self::assertSame([], $this->assignments());

        // Обычные страницы, включая похожие по началу пути, по-прежнему получают cookie и вариант.
        foreach (['/', '/administrator', '/t/abc'] as $path) {
            $res = $this->controller()->handle(new Request('GET', $path, ['user-agent' => self::UA]));
            self::assertArrayHasKey('Set-Cookie', $res->headers, $path);
            self::assertArrayNotHasKey('X-Robots-Tag', $res->headers, $path);
            self::assertStringNotContainsString('name="robots"', $res->body, $path);
        }
    }

    public function testPageHasSecurityHeaders(): void
    {
        $res = $this->get();
        self::assertStringContainsString("script-src 'self'", $res->headers['Content-Security-Policy'] ?? '');
        self::assertSame('DENY', $res->headers['X-Frame-Options'] ?? null);
    }

    public function testReturningVisitorKeepsTheCookieAndTheStoredVariantWins(): void
    {
        $hashed = Assigner::variant('smoke', self::VISITOR, ['a' => 50, 'b' => 50]);
        $stored = $hashed === 'a' ? 'b' : 'a';
        $this->app->get(Database::class)->run(
            "INSERT INTO experiment_assignments (visitor_id, experiment, variant, assigned_at) VALUES (?, 'smoke', ?, '2026-11-01 00:00:00')",
            [self::VISITOR, $stored],
        );
        $res = $this->get([$this->cookieName() => self::VISITOR]);
        self::assertArrayNotHasKey('Set-Cookie', $res->headers, 'действующая cookie не перевыдаётся');
        self::assertSame("smoke=$stored", self::meta($res), 'записанный первый показ главнее хэша');
        self::assertCount(1, $this->assignments());
    }

    public function testRepeatedVisitsDoNotDuplicateOrChangeTheAssignment(): void
    {
        $first = self::meta($this->get([$this->cookieName() => self::VISITOR]));
        $second = self::meta($this->get([$this->cookieName() => self::VISITOR]));
        self::assertSame($first, $second);
        self::assertCount(1, $this->assignments());
    }

    public function testInvalidCookieIsReplaced(): void
    {
        $res = $this->get([$this->cookieName() => 'garbage']);
        self::assertStringStartsWith('__Host-iq_v=', $res->headers['Set-Cookie'] ?? '');
        self::assertStringNotContainsString('garbage', $res->headers['Set-Cookie'] ?? '');
    }

    public function testBotsGetAVariantButNoAssignmentRow(): void
    {
        $res = $this->get([$this->cookieName() => self::VISITOR], 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)');
        self::assertSame('smoke=' . Assigner::variant('smoke', self::VISITOR, ['a' => 50, 'b' => 50]), self::meta($res));
        self::assertSame([], $this->assignments());
    }

    public function testSeveralExperimentsAreJoinedWithSemicolonsInRegistryOrder(): void
    {
        $registry = new Registry([
            'smoke' => ['variants' => ['a' => 1, 'b' => 1], 'active' => true],
            'off' => ['variants' => ['x' => 1], 'active' => false],
            'hero' => ['variants' => ['only' => 1], 'active' => true],
        ]);
        $res = $this->get([$this->cookieName() => self::VISITOR], controller: $this->controller($registry));
        self::assertMatchesRegularExpression('/^smoke=[ab];hero=only$/D', self::meta($res));
        self::assertCount(2, $this->assignments());
    }

    public function testNoActiveExperimentsStillGivesOneEmptyMeta(): void
    {
        $res = $this->get(controller: $this->controller(new Registry([])));
        self::assertSame('', self::meta($res));
    }

    public function testDatabaseFailureStillRendersThePage(): void
    {
        $this->app->get(Database::class)->run('DROP TABLE experiment_assignments');
        try {
            $res = $this->get([$this->cookieName() => self::VISITOR]);
            self::assertSame(200, $res->status);
            self::assertSame('smoke=' . Assigner::variant('smoke', self::VISITOR, ['a' => 50, 'b' => 50]), self::meta($res));
        } finally {
            // Следующим тестам схема нужна целиком: применяем миграцию аналитики заново (она идемпотентна).
            $db = $this->app->get(Database::class);
            foreach (Migrator::statements((string) file_get_contents($this->app->get(Config::class)->path('app/migrations/003_analytics.sql'))) as $sql) {
                $db->pdo()->exec($sql);
            }
        }
    }

    public function testMissingTemplateIs503(): void
    {
        $res = $this->get(controller: $this->controller(template: $this->template . '.missing'));
        self::assertSame(503, $res->status);
        self::assertArrayNotHasKey('Set-Cookie', $res->headers);
    }

    public function testMetaValuesAreEscaped(): void
    {
        self::assertSame(
            '<head><meta name="iq-exp" content="a=&lt;b&gt;;c=&quot;d&quot;"></head>',
            PageController::inject('<head></head>', ['a' => '<b>', 'c' => '"d"']),
        );
    }

    public function testHttpSiteUsesThePlainCookieName(): void
    {
        $cookie = new VisitorCookie(false);
        $controller = new PageController(
            $this->template,
            $cookie,
            new Assigner(new Registry(), $this->app->get(Database::class), $this->app->get(Clock::class)),
            new SecurityHeaders(false),
            $this->app->get(Logger::class),
        );
        self::assertStringStartsWith('iq_v=', $controller->handle(new Request('GET', '/'))->headers['Set-Cookie'] ?? '');
    }
}
