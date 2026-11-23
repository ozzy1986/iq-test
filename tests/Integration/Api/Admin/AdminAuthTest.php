<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api\Admin;

use Iq\Admin\AdminCookie;
use Iq\Admin\NativePasswordVerifier;
use Iq\Admin\PasswordVerifier;
use Iq\Http\Response;
use Iq\Http\Router;
use Iq\Infra\Config;
use Iq\Tests\Integration\Api\ApiTestCase;

/** Вход администратора: docs/api.md, раздел «Админка»; контракт — docs/analytics.md §7. */
final class AdminAuthTest extends ApiTestCase
{
    private const string PASSWORD = 'correct horse battery staple';
    private const string WRONG = 'Неверный пароль';
    private const string NEED_LOGIN = 'Нужен вход';

    /** Дешёвые параметры argon2id: настоящие (64 МБ, t=4) делают набор тестов заметно медленнее. */
    private static ?string $hash = null;

    private CountingVerifier $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        self::$hash ??= password_hash(self::PASSWORD, PASSWORD_ARGON2ID, ['memory_cost' => 1024, 'time_cost' => 1, 'threads' => 1]);
        $this->configure('https://iq.test', self::$hash);
        $this->verifier = new CountingVerifier(new NativePasswordVerifier());
        $this->app->instance(PasswordVerifier::class, $this->verifier);
    }

    private function configure(string $origin, ?string $hash): void
    {
        $c = $this->app->get(Config::class);
        $this->app->instance(Config::class, new Config($c->env, $origin, $c->secret, $c->db, $c->root, $hash));
    }

    private function login(string $password = self::PASSWORD, string $ip = self::IP): Response
    {
        return $this->send('POST', '/api/admin/login', ['password' => $password], $ip);
    }

    private function adminCookieName(): string
    {
        return $this->app->get(AdminCookie::class)->name();
    }

    /** @return list<string> */
    private static function cookieParts(Response $res): array
    {
        $header = self::header($res, 'Set-Cookie');
        self::assertNotNull($header, 'есть Set-Cookie');
        return array_map('trim', explode(';', $header));
    }

    /** @return list<array{action: string, detail: mixed}> */
    private function adminLog(): array
    {
        return array_map(
            static fn (array $r): array => [
                'action' => self::strAt($r, 'action'),
                'detail' => is_string($r['detail']) ? json_decode($r['detail'], true, 4, JSON_THROW_ON_ERROR) : null,
            ],
            $this->db()->all('SELECT action, detail FROM admin_log ORDER BY id'),
        );
    }

    public function testCorrectPasswordLogsInAndMeConfirms(): void
    {
        $clock = $this->freezeClock();
        $res = $this->login();

        self::assertSame(200, $res->status);
        $expected = ['admin' => true, 'expires_at' => '2026-11-23T00:00:00+00:00'];
        self::assertSame($expected, $this->decode($res));

        $clock->advance('+1 hour');
        $me = $this->send('GET', '/api/admin/me');
        self::assertSame(200, $me->status);
        self::assertSame($expected, $this->decode($me), 'срок не продлевается обращениями');
        self::assertSame([['action' => 'login_ok', 'detail' => null]], $this->adminLog());
    }

    public function testWrongPasswordIsAGeneric401WithoutCookie(): void
    {
        foreach ([['password' => 'nope'], ['password' => ''], ['password' => 123], []] as $body) {
            $res = $this->send('POST', '/api/admin/login', $body);
            $this->assertError($res, 401, self::WRONG);
            self::assertNull(self::header($res, 'Set-Cookie'));
        }
        self::assertSame(4, $this->verifier->calls, 'пароль проверяется и для пустого/нестрокового ввода — одно и то же время');
        self::assertSame(array_fill(0, 4, ['action' => 'login_fail', 'detail' => null]), $this->adminLog());
        $this->assertError($this->send('GET', '/api/admin/me'), 401, self::NEED_LOGIN);
    }

    public function testCookieAttributesOverHttps(): void
    {
        $parts = self::cookieParts($this->login());

        self::assertMatchesRegularExpression('/^__Host-iq_admin=[A-Za-z0-9_-]{43}$/D', $parts[0], '256 бит в base64url');
        foreach (['HttpOnly', 'Secure', 'SameSite=Strict', 'Path=/', 'Max-Age=43200'] as $attr) {
            self::assertContains($attr, $parts);
        }
        self::assertEmpty(preg_grep('/^Domain=/i', $parts), '__Host- запрещает Domain');
    }

    public function testCookieAttributesOverHttp(): void
    {
        $this->configure('http://localhost:5173', self::$hash);
        $parts = self::cookieParts($this->login());

        self::assertMatchesRegularExpression('/^iq_admin=[A-Za-z0-9_-]{43}$/D', $parts[0], 'без Secure браузер отвергнет __Host-');
        self::assertNotContains('Secure', $parts);
        foreach (['HttpOnly', 'SameSite=Strict', 'Path=/', 'Max-Age=43200'] as $attr) {
            self::assertContains($attr, $parts);
        }
    }

    public function testSessionExpiresAfter12Hours(): void
    {
        $clock = $this->freezeClock();
        self::assertSame(200, $this->login()->status);

        $clock->advance('+12 hours -1 second');
        self::assertSame(200, $this->send('GET', '/api/admin/me')->status);

        $clock->advance('+1 second');
        $this->assertError($this->send('GET', '/api/admin/me'), 401, self::NEED_LOGIN);
    }

    public function testLogoutRevokesTheSessionServerSide(): void
    {
        self::assertSame(200, $this->login()->status);
        $saved = $this->cookies;

        $res = $this->send('POST', '/api/admin/logout');
        self::assertSame(204, $res->status);
        $parts = self::cookieParts($res);
        self::assertSame('__Host-iq_admin=', $parts[0]);
        self::assertContains('Max-Age=0', $parts);
        self::assertArrayNotHasKey($this->adminCookieName(), $this->cookies, 'браузер удалил cookie');

        // Сохранённая копия cookie (украденная, из другой вкладки) больше не действует.
        $this->cookies = $saved;
        $this->assertError($this->send('GET', '/api/admin/me'), 401, self::NEED_LOGIN);
        $this->assertError($this->send('POST', '/api/admin/logout'), 401, self::NEED_LOGIN);
        self::assertSame(['login_ok', 'logout'], array_column($this->adminLog(), 'action'));
    }

    public function testLoginRotatesTheSession(): void
    {
        self::assertSame(200, $this->login()->status);
        $first = $this->cookies;

        self::assertSame(200, $this->login()->status);
        self::assertNotSame($first[$this->adminCookieName()], $this->cookies[$this->adminCookieName()]);
        self::assertSame(200, $this->send('GET', '/api/admin/me')->status);

        $this->cookies = $first;
        $this->assertError($this->send('GET', '/api/admin/me'), 401, self::NEED_LOGIN);
    }

    public function testTamperedOrForgedCookieIsRejected(): void
    {
        self::assertSame(200, $this->login()->status);
        $name = $this->adminCookieName();
        $real = $this->cookies[$name];
        $flipped = substr($real, 0, -1) . ($real[-1] === 'A' ? 'B' : 'A');

        $forged = [
            $flipped,
            $real . 'A',
            substr($real, 0, -1),
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            bin2hex(random_bytes(32)),
            '',
            $real . "\0",
            ' ' . $real,
        ];
        foreach ($forged as $value) {
            $this->cookies = [$name => $value];
            $this->assertError($this->send('GET', '/api/admin/me'), 401, self::NEED_LOGIN);
        }
        // Cookie с правильным значением, но под http-именем на https-сайте, не принимается (нет гарантий __Host-).
        $this->cookies = ['iq_admin' => $real];
        $this->assertError($this->send('GET', '/api/admin/me'), 401, self::NEED_LOGIN);
    }

    /** В базе — HMAC от значения cookie, а не оно само и не простой sha256: запись в таблицу не даёт входа. */
    public function testDatabaseStoresOnlyAKeyedHashOfTheCookie(): void
    {
        self::assertSame(200, $this->login()->status);
        $token = $this->cookies[$this->adminCookieName()];
        $row = $this->db()->one('SELECT id_hash FROM admin_sessions');
        self::assertNotNull($row);
        $stored = self::strAt($row, 'id_hash');

        self::assertSame(32, strlen($stored));
        self::assertNotSame(hash('sha256', $token, true), $stored);
        self::assertStringNotContainsString($token, $stored);

        // Строка, вставленная в обход сервера с sha256 своей cookie, входа не даёт.
        $mine = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->db()->run(
            'INSERT INTO admin_sessions (id_hash, created_at, expires_at) VALUES (?, UTC_TIMESTAMP(3), UTC_TIMESTAMP(3) + INTERVAL 1 HOUR)',
            [hash('sha256', $mine, true)],
        );
        $this->cookies = [$this->adminCookieName() => $mine];
        $this->assertError($this->send('GET', '/api/admin/me'), 401, self::NEED_LOGIN);
    }

    public function testRateLimitAppliesBeforePasswordCheck(): void
    {
        $this->freezeClock();
        for ($i = 0; $i < 5; $i++) {
            $this->assertError($this->login('wrong'), 401, self::WRONG);
        }
        $res = $this->login();
        self::assertSame(429, $res->status, 'шестая попытка за минуту — отказ, даже с верным паролем');
        self::assertNotNull(self::header($res, 'Retry-After'));
        self::assertSame(5, $this->verifier->calls, 'отклонённая лимитом попытка пароль не проверяет');

        self::assertSame(200, $this->login(ip: '198.51.100.9')->status, 'лимит — на адрес');
    }

    public function testDailyLimitIs20Attempts(): void
    {
        $clock = $this->freezeClock();
        for ($i = 0; $i < 20; $i++) {
            if ($i > 0 && $i % 5 === 0) {
                $clock->advance('+1 minute');
            }
            $this->assertError($this->login('wrong'), 401, self::WRONG);
        }
        $clock->advance('+1 minute');
        $res = $this->login();
        self::assertSame(429, $res->status);
        self::assertSame(20, $this->verifier->calls);

        $clock->advance('+1 day');
        self::assertSame(200, $this->login()->status, 'новые сутки — новый счёт');
    }

    /** Без хэша в config.php войти нельзя никаким паролем; время ответа — как при настоящей проверке. */
    public function testNoHashConfiguredMeansNoLogin(): void
    {
        $this->configure('https://iq.test', null);
        foreach ([self::PASSWORD, '', 'admin', 'password'] as $password) {
            $res = $this->login($password);
            $this->assertError($res, 401, self::WRONG);
            self::assertNull(self::header($res, 'Set-Cookie'));
        }
        self::assertSame(4, $this->verifier->calls, 'проверка идёт против заглушки, чтобы время не выдавало настройку');
        self::assertSame(
            array_fill(0, 4, ['action' => 'login_fail', 'detail' => ['reason' => 'no_password_hash']]),
            $this->adminLog(),
        );
    }

    /** Заглушка, против которой идёт проверка без хэша, — настоящий argon2id, но ни один пароль ей не подходит. */
    public function testNoHashConfiguredWithTheRealVerifierStillRefuses(): void
    {
        $this->configure('https://iq.test', null);
        $this->app->instance(PasswordVerifier::class, new NativePasswordVerifier());
        foreach (['', 'admin', self::PASSWORD] as $password) {
            $this->assertError($this->login($password), 401, self::WRONG);
        }
    }

    public function testLoginIsProtectedByTheOriginCheck(): void
    {
        $body = (string) json_encode(['password' => self::PASSWORD]);
        $headers = ['content-type' => 'application/json', 'content-length' => (string) strlen($body)];
        foreach ([[], ['origin' => 'https://evil.example'], ['origin' => 'null']] as $origin) {
            $res = $this->rawRequest('POST', '/api/admin/login', $body, $headers + $origin);
            $this->assertError($res, 403, 'Запрос отклонён');
        }
        self::assertSame(0, $this->verifier->calls);
        self::assertSame([], $this->adminLog());
    }

    public function testGuardProtectsRoutesAndPassesTheSession(): void
    {
        $this->app->get(Router::class)->get('/api/admin/test-only', static fn () => ['secret' => 'payments']);

        $this->assertError($this->send('GET', '/api/admin/test-only'), 401, self::NEED_LOGIN);
        self::assertSame(200, $this->login()->status);
        $res = $this->send('GET', '/api/admin/test-only');
        self::assertSame(200, $res->status);
        self::assertSame(['secret' => 'payments'], $this->decode($res));
    }

    /** Защита — по умолчанию для всего /api/admin/: забытая опция у нового маршрута его не открывает. */
    public function testGuardIsOnByDefaultForTheAdminPrefixAndCanBeRequestedElsewhere(): void
    {
        $router = $this->app->get(Router::class);
        $router->get('/api/admin/forgot-option', static fn () => ['ok' => true]);
        $router->get('/api/elsewhere', static fn () => ['ok' => true], ['admin' => true]);

        $this->assertError($this->send('GET', '/api/admin/forgot-option'), 401, self::NEED_LOGIN);
        $this->assertError($this->send('GET', '/api/elsewhere'), 401, self::NEED_LOGIN);
        self::assertSame(200, $this->login()->status);
        self::assertSame(200, $this->send('GET', '/api/admin/forgot-option')->status);
        self::assertSame(200, $this->send('GET', '/api/elsewhere')->status);
    }

    /** Опечатка в опции ('admin' => 'yes') — ошибка разработчика, маршрут не открывается: 500, а не пропуск. */
    public function testMalformedAdminOptionFailsClosed(): void
    {
        $this->app->get(Router::class)->get('/api/admin/typo', static fn () => ['secret' => 'payments'], ['admin' => 'no']);
        self::assertSame(200, $this->login()->status);

        $res = $this->send('GET', '/api/admin/typo');
        self::assertSame(500, $res->status);
        self::assertStringNotContainsString('payments', $res->body);
    }

    public function testAdminResponsesAreNotCachedOrIndexed(): void
    {
        foreach ([$this->login('wrong'), $this->login(), $this->send('GET', '/api/admin/me')] as $res) {
            self::assertSame('no-store', self::header($res, 'Cache-Control'));
            self::assertSame('noindex', self::header($res, 'X-Robots-Tag'));
        }
    }

    public function testExpiredSessionsArePurgedOnLogin(): void
    {
        $clock = $this->freezeClock();
        self::assertSame(200, $this->login()->status);
        self::assertSame(204, $this->send('POST', '/api/admin/logout')->status);
        self::assertSame(200, $this->login()->status);
        self::assertSame(2, $this->countRows('SELECT COUNT(*) AS n FROM admin_sessions'));

        $clock->advance('+13 hours');
        self::assertSame(200, $this->login()->status);
        self::assertSame(1, $this->countRows('SELECT COUNT(*) AS n FROM admin_sessions'), 'остались только живые');
    }
}
