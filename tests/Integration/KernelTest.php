<?php

declare(strict_types=1);

namespace Iq\Tests\Integration;

use Iq\Container;
use Iq\Http\Router;
use Iq\Infra\Database;
use Iq\Infra\Migrator;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

final class KernelTest extends TestCase
{
    private Container $app;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
    }

    public function testHealthIsOkAndCarriesSecurityHeaders(): void
    {
        $res = TestApp::call($this->app, 'GET', '/api/health');
        self::assertSame(200, $res->status);
        self::assertSame(['status' => 'ok'], TestApp::json($res));
        self::assertSame('nosniff', $res->headers['X-Content-Type-Options']);
        self::assertSame('no-store', $res->headers['Cache-Control']);
        self::assertStringContainsString("default-src 'none'", $res->headers['Content-Security-Policy']);
        self::assertArrayHasKey('Strict-Transport-Security', $res->headers);
    }

    public function testUnknownRouteIsJson404(): void
    {
        $res = TestApp::call($this->app, 'GET', '/api/nope');
        self::assertSame(404, $res->status);
        self::assertArrayHasKey('detail', TestApp::json($res));
    }

    public function testUnexpectedErrorIsNeutral500WithoutDetailsLeak(): void
    {
        $this->app->get(Router::class)->get('/api/boom', static fn () => throw new \RuntimeException('секретная деталь'));
        $res = TestApp::call($this->app, 'GET', '/api/boom');
        self::assertSame(500, $res->status);
        self::assertSame(['detail' => 'Внутренняя ошибка. Попробуйте ещё раз.'], TestApp::json($res));
        self::assertStringNotContainsString('секрет', $res->body);
    }

    public function testMigrationsCreateAllTablesAndAreIdempotent(): void
    {
        $db = $this->app->get(Database::class);
        $tables = array_column($db->all('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY t'), 't');
        // Подмножество, а не точный список: параллельные модули добавляют свои миграции и таблицы.
        $expected = ['calibrations', 'events', 'payments', 'rate_limits', 'schema_migrations', 'subscriptions', 'test_sessions',
            'visitors', 'visits', 'analytics_events', 'question_timings', 'experiment_assignments', 'admin_log', 'admin_sessions'];
        foreach ($expected as $table) {
            self::assertContains($table, $tables);
        }

        $this->app->get(Migrator::class)->ensureUpToDate();  // второй прогон ничего не ломает
        $files = glob(dirname(__DIR__, 2) . '/app/migrations/*.sql') ?: [];
        $latest = 0;
        foreach ($files as $file) {
            $latest = max($latest, (int) basename($file));  // «003_analytics.sql» → 3
        }
        self::assertSame(['v' => $latest], $db->one('SELECT MAX(version) AS v FROM schema_migrations'));  // номер последнего файла в app/migrations
    }

    public function testDatabaseSessionIsUtc(): void
    {
        self::assertSame(['tz' => '+00:00'], $this->app->get(Database::class)->one('SELECT @@session.time_zone AS tz'));
    }
}
