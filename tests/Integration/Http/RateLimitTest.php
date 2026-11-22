<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Http;

use Iq\Container;
use Iq\Http\RateLimiter;
use Iq\Http\Response;
use Iq\Http\Router;
use Iq\Infra\Clock;
use Iq\Infra\Config;
use Iq\Infra\Database;
use Iq\Tests\TestApp;
use Iq\Tests\Unit\Http\Middleware\MutableClock;
use PHPUnit\Framework\TestCase;

final class RateLimitTest extends TestCase
{
    private Container $app;
    private MutableClock $clock;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        // 2026-01-01 00:00:10 UTC: до конца минуты 50 секунд
        $this->clock = new MutableClock(self::at(1, 1, 0, 0, 10));
        $this->app->instance(Clock::class, $this->clock);
        // Случайная чистка старых окон выключена: тесты ниже сами считают строки прошлых окон.
        $this->app->instance(RateLimiter::class, new RateLimiter($this->app->get(Database::class), $this->clock, $this->app->get(Config::class), purgeOneIn: 0));
        $router = $this->app->get(Router::class);
        $router->post('/api/t/a', static fn (): array => ['ok' => true], ['limit' => ['a', 3]]);
        $router->post('/api/t/b', static fn (): array => ['ok' => true], ['limit' => ['b', 2]]);
        $router->get('/api/t/free', static fn (): array => ['ok' => true]);
    }

    private function hit(string $path, string $ip = '203.0.113.7'): Response
    {
        return TestApp::call($this->app, 'POST', $path, [], ip: $ip);
    }

    private function rows(string $sql = 'SELECT COUNT(*) AS n FROM rate_limits'): int
    {
        $n = $this->app->get(Database::class)->one($sql)['n'] ?? null;
        self::assertIsInt($n);
        return $n;
    }

    /** Unix-время в январе-феврале 2026 по UTC. */
    private static function at(int $month, int $day, int $hour, int $minute, int $second): int
    {
        return (new \DateTimeImmutable(sprintf('2026-%02d-%02d %02d:%02d:%02d', $month, $day, $hour, $minute, $second), new \DateTimeZone('UTC')))->getTimestamp();
    }

    public function testAllowsExactlyPerMinuteThenBlocksWithRetryAfter(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            self::assertSame(200, $this->hit('/api/t/a')->status, "запрос $i");
        }
        $res = $this->hit('/api/t/a');
        self::assertSame(429, $res->status);
        self::assertSame(['detail' => 'Слишком много запросов. Попробуйте через минуту.'], TestApp::json($res));
        self::assertSame('50', $res->headers['Retry-After']);
        self::assertSame(429, $this->hit('/api/t/a')->status);
    }

    public function testRetryAfterIsAtLeastOneSecond(): void
    {
        $this->clock->unix = self::at(1, 1, 0, 0, 59);
        for ($i = 0; $i < 3; $i++) {
            $this->hit('/api/t/a');
        }
        self::assertSame('1', $this->hit('/api/t/a')->headers['Retry-After']);
    }

    public function testBucketsAreIndependent(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->hit('/api/t/a');
        }
        self::assertSame(429, $this->hit('/api/t/a')->status);
        self::assertSame(200, $this->hit('/api/t/b')->status);
        self::assertSame(200, $this->hit('/api/t/b')->status);
        self::assertSame(429, $this->hit('/api/t/b')->status);
    }

    public function testIpsAreIndependent(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->hit('/api/t/a', '198.51.100.1');
        }
        self::assertSame(429, $this->hit('/api/t/a', '198.51.100.1')->status);
        self::assertSame(200, $this->hit('/api/t/a', '198.51.100.2')->status);
    }

    public function testNewMinuteResetsCounter(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->hit('/api/t/a');
        }
        $this->clock->unix = self::at(1, 1, 0, 1, 0);
        self::assertSame(200, $this->hit('/api/t/a')->status);
    }

    public function testRoutesWithoutLimitAreNotLimitedAndWriteNothing(): void
    {
        for ($i = 0; $i < 20; $i++) {
            self::assertSame(200, TestApp::call($this->app, 'GET', '/api/t/free')->status);
        }
        self::assertSame(0, $this->rows());
    }

    public function testIpIsStoredOnlyAsHmac(): void
    {
        $ip = '203.0.113.77';
        $this->hit('/api/t/a', $ip);
        $rows = $this->app->get(Database::class)->all('SELECT bucket, key_hash, window_start, hits FROM rate_limits');
        self::assertCount(1, $rows);
        $key = $this->app->get(Config::class)->secret . '2026-01-01';
        self::assertSame(hash_hmac('sha256', $ip, $key, true), $rows[0]['key_hash']);
        self::assertSame(self::at(1, 1, 0, 0, 0), $rows[0]['window_start']);
        self::assertSame(1, $rows[0]['hits']);
        // Нигде в строке нет ни адреса, ни его хэшей без соли.
        $dump = serialize($rows[0]) . bin2hex(serialize($rows[0]));
        foreach ([$ip, bin2hex($ip), md5($ip), sha1($ip), hash('sha256', $ip)] as $needle) {
            self::assertStringNotContainsString($needle, $dump);
        }
    }

    public function testKeyChangesWithTheDay(): void
    {
        $this->hit('/api/t/a');
        $this->clock->unix = self::at(1, 2, 0, 0, 10);
        $this->hit('/api/t/a');
        self::assertSame(2, $this->rows('SELECT COUNT(DISTINCT key_hash) AS n FROM rate_limits'));
    }

    /**
     * cron для purge() нет — таблица росла бы на строку в минуту на каждый адрес и корзину, пока не кончится
     * место на хостинге. Лимитер чистит прошлые окна сам, в среднем раз в $purgeOneIn запросов.
     */
    public function testHitPurgesFinishedWindowsByItself(): void
    {
        $limiter = new RateLimiter($this->app->get(Database::class), $this->clock, $this->app->get(Config::class), purgeOneIn: 1);
        $limiter->hit('a', '198.51.100.1', 3);
        $limiter->hit('a', '198.51.100.2', 3);
        $this->clock->unix = self::at(1, 1, 0, 5, 10);
        $limiter->hit('a', '198.51.100.1', 3);
        self::assertSame(1, $this->rows());
        self::assertSame(1, $this->rows('SELECT COUNT(*) AS n FROM rate_limits WHERE window_start = ' . self::at(1, 1, 0, 5, 0)));
    }

    /** Минутная чистка не должна съесть суточное окно: оно начато в полночь, то есть «раньше» текущей минуты. */
    public function testMinutePurgeKeepsTheRunningDailyWindow(): void
    {
        $limiter = new RateLimiter($this->app->get(Database::class), $this->clock, $this->app->get(Config::class), purgeOneIn: 1);
        for ($i = 0; $i < 2; $i++) {
            $limiter->hit('d', '198.51.100.1', 2, 86400);
        }
        $this->clock->unix = self::at(1, 1, 12, 0, 0);
        $limiter->hit('a', '198.51.100.1', 3);
        $limiter->hit('a', '198.51.100.1', 3);
        self::assertSame(2, $this->rows('SELECT hits AS n FROM rate_limits WHERE bucket = \'d\''));
        self::assertNotNull($limiter->hit('d', '198.51.100.1', 2, 86400));
    }

    public function testDailyWindowRetryAfterIsSecondsLeftInTheDay(): void
    {
        // 00:00:10 UTC: до конца суток 86390 секунд
        self::assertNull($this->app->get(RateLimiter::class)->hit('d', '198.51.100.1', 1, 86400));
        self::assertSame(86390, $this->app->get(RateLimiter::class)->hit('d', '198.51.100.1', 1, 86400));
        $this->clock->unix = self::at(1, 2, 0, 0, 0);
        self::assertNull($this->app->get(RateLimiter::class)->hit('d', '198.51.100.1', 1, 86400));
    }

    public function testRouteWithSeveralLimitsStopsAtTheFirstExceededOne(): void
    {
        $this->app->get(Router::class)->post('/api/t/two', static fn (): array => ['ok' => true], ['limit' => [['m', 2], ['dd', 3, 86400]]]);
        $this->hit('/api/t/two');
        $this->hit('/api/t/two');
        $blocked = $this->hit('/api/t/two');
        self::assertSame(429, $blocked->status);
        self::assertSame('50', $blocked->headers['Retry-After'], 'минутный лимит сработал первым');
        self::assertSame(2, $this->rows('SELECT hits AS n FROM rate_limits WHERE bucket = \'dd\''), 'отклонённый запрос суточный не расходует');

        // Следующая минута: минутный лимит свободен, суточный (3) ещё держит один запрос — потом 429 с остатком суток.
        $this->clock->unix = self::at(1, 1, 0, 1, 10);
        self::assertSame(200, $this->hit('/api/t/two')->status);
        $res = $this->hit('/api/t/two');
        self::assertSame(429, $res->status);
        self::assertSame(['detail' => 'Слишком много запросов. Попробуйте через минуту.'], TestApp::json($res));
        self::assertSame((string) (86400 - 70), $res->headers['Retry-After']);
    }

    public function testMalformedLimitOptionIsRejected(): void
    {
        $this->app->get(Router::class)->post('/api/t/bad', static fn (): array => ['ok' => true], ['limit' => [['x', 'many']]]);
        self::assertSame(500, $this->hit('/api/t/bad')->status, 'ошибка в описании маршрута — 500, а не пропуск без лимита');
    }

    public function testPurgeKeepsCurrentWindowCounting(): void
    {
        $limiter = new RateLimiter($this->app->get(Database::class), $this->clock, $this->app->get(Config::class), purgeOneIn: 1);
        for ($i = 0; $i < 3; $i++) {
            self::assertNull($limiter->hit('a', '198.51.100.1', 3));
        }
        self::assertNotNull($limiter->hit('a', '198.51.100.1', 3));
    }

    /** У IPv6-клиента целая сеть /64: адреса внутри неё — один ключ, иначе лимит обходится сменой адреса. */
    public function testIpv6AddressesOfOneSlash64ShareTheLimit(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            self::assertSame(200, $this->hit('/api/t/a', "2001:db8:1:2::$i")->status);
        }
        self::assertSame(429, $this->hit('/api/t/a', '2001:db8:1:2:ffff:ffff:ffff:ffff')->status);
        self::assertSame(429, $this->hit('/api/t/a', '2001:0DB8:0001:0002:0:0:0:abcd')->status);
        self::assertSame(200, $this->hit('/api/t/a', '2001:db8:1:3::1')->status);
    }

    public function testIpv4MappedIpv6CountsAsTheIpv4Address(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->hit('/api/t/a', '198.51.100.9');
        }
        self::assertSame(429, $this->hit('/api/t/a', '::ffff:198.51.100.9')->status);
        self::assertSame(200, $this->hit('/api/t/a', '::ffff:198.51.100.10')->status);
    }

    public function testPurgeRemovesOldWindowsOnly(): void
    {
        $this->hit('/api/t/a');
        $this->clock->unix = self::at(1, 1, 0, 5, 10);
        $this->hit('/api/t/a');
        self::assertSame(1, $this->app->get(RateLimiter::class)->purge(self::at(1, 1, 0, 5, 0)));
        self::assertSame(1, $this->rows());
    }
}
