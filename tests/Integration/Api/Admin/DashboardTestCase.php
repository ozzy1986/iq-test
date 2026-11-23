<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api\Admin;

use Iq\Http\Kernel;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Infra\Clock;
use Iq\Infra\Config;
use Iq\Summary\Rollup;
use Iq\Tests\FrozenClock;
use Iq\Tests\Integration\Api\ApiTestCase;
use Iq\Tests\Integration\Summary\SummaryFixture;

/** Основа тестов отчётов админки: данные SummaryFixture, пересчитанные сводки (22 и 21 ноября по Москве), вход выполнен. */
abstract class DashboardTestCase extends ApiTestCase
{
    protected const string PASSWORD = 'dashboard test password';

    private static ?string $hash = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::$hash ??= password_hash(self::PASSWORD, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
        $c = $this->app->get(Config::class);
        $this->app->instance(Config::class, new Config($c->env, $c->origin, $c->secret, $c->db, $c->root, self::$hash));
        $this->app->instance(Clock::class, new FrozenClock(SummaryFixture::NOW));
        (new SummaryFixture($this->db()))->standard();
        self::assertNotNull($this->app->get(Rollup::class)->run(2));
        self::assertSame(200, $this->send('POST', '/api/admin/login', ['password' => self::PASSWORD])->status);
    }

    /** @param array<string, string> $query */
    protected function get(string $path, array $query = []): Response
    {
        return $this->app->get(Kernel::class)->handle(new Request('GET', $path, [], '', query: $query, cookies: $this->cookies, ip: self::IP));
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    protected function ok(string $path, array $query = []): array
    {
        $res = $this->get($path, $query);
        self::assertSame(200, $res->status, $res->body);
        return $this->decode($res);
    }
}
