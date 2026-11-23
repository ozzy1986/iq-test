<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

use Iq\Billing\Charge;
use Iq\Billing\PaymentProvider;
use Iq\Container;
use Iq\Http\Kernel;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Identity\ProfileCookie;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Основа сквозных тестов API. Контракт — docs/api.md; здесь только инфраструктура:
 * запросы, чтение правильных ответов из базы, подмена оплаты и часов.
 */
abstract class ApiTestCase extends TestCase
{
    /** Адрес клиента по умолчанию; лимиты частоты считаются по нему. */
    protected const IP = '203.0.113.7';

    /** Момент, от которого отсчитываются замороженные часы. */
    protected const BASE_TIME = '2026-11-22T12:00:00+00:00';

    protected const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    /** Тариф из docs/api.md, раздел «Типы». */
    protected const PLAN = [
        'id' => 'monthly',
        'title' => 'Подписка',
        'currency' => 'RUB',
        'trial_amount' => 2900,
        'trial_days' => 7,
        'amount' => 39900,
        'period_days' => 30,
    ];

    /** Предложение, пока подписки не было: пробный период. */
    protected const TRIAL_OFFER = ['trial' => true, 'amount' => 2900, 'days' => 7];

    /** Предложение вернувшемуся профилю: полная цена. */
    protected const FULL_OFFER = ['trial' => false, 'amount' => 39900, 'days' => 30];

    /** Категории в порядке документа (ключ → название). */
    protected const CATEGORY_TITLES = [
        'pattern' => 'Визуальные паттерны',
        'num' => 'Числовые закономерности',
        'logic' => 'Логические выводы',
        'verbal' => 'Вербальная логика',
    ];

    /** Ключи, которых в вопросах клиенту быть не должно: они только на сервере. */
    protected const SECRET_KEYS = ['"correct":', '"explain":', '"difficulty":', '"kind":', '"cat":'];

    protected Container $app;

    /**
     * Cookie «браузера», от имени которого идут запросы: send() их отправляет и запоминает Set-Cookie.
     *
     * @var array<string, string>
     */
    protected array $cookies = [];

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->cookies = [];
    }

    /** @param array<string, mixed>|null $json */
    protected function send(string $method, string $path, ?array $json = null, string $ip = self::IP): Response
    {
        $res = TestApp::call($this->app, $method, $path, $json, cookies: $this->cookies, ip: $ip);
        $this->rememberCookie($res);
        return $res;
    }

    /** Дальше запросы идут из другого браузера: без cookie, профиль выдаст первый POST /api/sessions. */
    protected function newBrowser(): void
    {
        $this->cookies = [];
    }

    /** Дальше запросы идут от браузера с подписанной cookie этого профиля (прохождения, положенные в базу). */
    protected function actAs(string $profileId): void
    {
        $this->cookies = [$this->cookieName() => $this->app->get(ProfileCookie::class)->sign($profileId)];
    }

    /** Имя cookie профиля при текущей конфигурации (по https — с префиксом __Host-). */
    protected function cookieName(): string
    {
        return $this->app->get(ProfileCookie::class)->name();
    }

    /** Профиль текущего «браузера» — из его cookie, как его видит сервер. */
    protected function currentProfile(): string
    {
        $profile = $this->app->get(ProfileCookie::class)->verify($this->cookies[$this->cookieName()] ?? null);
        self::assertNotNull($profile, 'у браузера есть действующая cookie профиля');
        return $profile;
    }

    /** Как браузер: Set-Cookie «имя=значение; атрибуты» запоминается, Max-Age=0 — удаляет. */
    private function rememberCookie(Response $res): void
    {
        $header = self::header($res, 'Set-Cookie');
        if ($header === null) {
            return;
        }
        [$pair] = explode(';', $header, 2);
        [$name, $value] = explode('=', $pair, 2) + [1 => ''];
        if (preg_match('/;\s*Max-Age=0(;|$)/i', $header) === 1) {
            unset($this->cookies[$name]);
        } else {
            $this->cookies[$name] = $value;
        }
    }

    /**
     * Запрос в обход TestApp: нужен там, где заголовки надо убрать, а не подменить (Origin, Content-Length).
     *
     * @param array<string, string> $headers имена в нижнем регистре
     */
    protected function rawRequest(string $method, string $path, string $body, array $headers, string $ip = self::IP): Response
    {
        return $this->app->get(Kernel::class)->handle(new Request($method, $path, $headers, $body, cookies: $this->cookies, ip: $ip));
    }

    /** @return array<string, mixed> */
    protected function decode(Response $res): array
    {
        return TestApp::json($res);
    }

    protected function db(): Database
    {
        return $this->app->get(Database::class);
    }

    protected function freezeClock(): FrozenClock
    {
        $clock = new FrozenClock(self::BASE_TIME);
        $this->app->instance(Clock::class, $clock);
        return $clock;
    }

    /** Провайдер оплаты: каждое списание завершается указанным исходом. */
    protected function payWith(bool $succeeds): void
    {
        $this->app->instance(PaymentProvider::class, new class ($succeeds) implements PaymentProvider {
            public function __construct(private readonly bool $succeeds)
            {
            }

            public function name(): string
            {
                return 'mock';
            }

            public function charge(int $amount, string $currency, string $email, string $reference, string $idempotencyKey): Charge
            {
                return new Charge('mock', $this->succeeds, null);
            }

            public function status(string $idempotencyKey): ?Charge
            {
                return null;
            }
        });
    }

    /** Ошибка в формате {"detail": "..."} с нужным кодом и текстом. */
    protected function assertError(Response $res, int $status, string $detail): void
    {
        self::assertSame($status, $res->status);
        self::assertSame(['detail' => $detail], $this->decode($res));
    }

    /** @return array<string, mixed> состояние прохождения, 201; профиль — из cookie текущего браузера (или новый) */
    protected function createSession(): array
    {
        $res = $this->send('POST', '/api/sessions');
        self::assertSame(201, $res->status);
        return $this->decode($res);
    }

    /** @return array<string, mixed> */
    protected function state(string $sessionId): array
    {
        $res = $this->send('GET', "/api/sessions/$sessionId");
        self::assertSame(200, $res->status);
        return $this->decode($res);
    }

    protected function finish(string $sessionId): Response
    {
        return $this->send('POST', "/api/sessions/$sessionId/finish");
    }

    /**
     * Проходит тест целиком: создание, ответы на все 30 заданий, завершение.
     *
     * @return array<string, mixed> состояние после завершения
     */
    protected function finishedSession(bool $correct = true): array
    {
        $id = self::idOf($this->createSession());
        $this->answerAll($id, $correct);
        $res = $this->finish($id);
        self::assertSame(200, $res->status);
        return $this->decode($res);
    }

    /**
     * Завершённый тест, оплаченный через провайдера по умолчанию.
     *
     * @return array<string, mixed> состояние после оплаты
     */
    protected function paidSession(bool $correct = true): array
    {
        $state = $this->finishedSession($correct);
        $res = $this->checkout(self::idOf($state));
        self::assertSame(200, $res->status);
        return $this->decode($res);
    }

    protected function checkout(string $sessionId, string $email = 'buyer@example.com'): Response
    {
        return $this->send('POST', "/api/sessions/$sessionId/checkout", ['email' => $email]);
    }

    /**
     * Отвечает на все 30 вопросов. Верные ответы берутся из базы, клиент их не видит.
     * Неверный вариант — соседний по кругу: он всегда отличается от верного.
     */
    protected function answerAll(string $sessionId, bool $correct): void
    {
        foreach ($this->answerKey($sessionId) as $q) {
            $option = $correct ? $q['correct'] : ($q['correct'] + 1) % $q['options'];
            $res = $this->send('PUT', "/api/sessions/$sessionId/answers/{$q['id']}", ['option' => $option]);
            self::assertSame(200, $res->status, "ответ на {$q['id']}");
        }
    }

    /** @return list<array{id: string, correct: int, options: int}> */
    protected function answerKey(string $sessionId): array
    {
        $row = $this->db()->one('SELECT questions FROM test_sessions WHERE id = ?', [$sessionId]);
        self::assertNotNull($row, 'прохождение есть в базе');
        /** @var list<array{id: string, correct: int, options: list<mixed>}> $questions */
        $questions = json_decode(self::strAt($row, 'questions'), true, 512, JSON_THROW_ON_ERROR);
        return array_map(
            static fn (array $q): array => ['id' => $q['id'], 'correct' => $q['correct'], 'options' => count($q['options'])],
            $questions,
        );
    }

    /** @return list<array<string, mixed>> */
    protected function paymentRows(string $sessionId): array
    {
        return $this->db()->all('SELECT * FROM payments WHERE session_id = ? ORDER BY id', [$sessionId]);
    }

    /** @param array<string|int, mixed> $params */
    protected function countRows(string $sql, array $params = []): int
    {
        $row = $this->db()->one($sql, $params);
        self::assertNotNull($row);
        return self::intAt($row, 'n');
    }

    protected function eventCount(string $name, ?string $sessionId = null): int
    {
        if ($sessionId === null) {
            return $this->countRows('SELECT COUNT(*) AS n FROM events WHERE name = ?', [$name]);
        }
        return $this->countRows('SELECT COUNT(*) AS n FROM events WHERE name = ? AND session_id = ?', [$name, $sessionId]);
    }

    protected static function header(Response $res, string $name): ?string
    {
        foreach ($res->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $data */
    protected static function idOf(array $data): string
    {
        return self::strAt($data, 'id');
    }

    /** @param array<string, mixed> $data */
    protected static function strAt(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        self::assertIsString($value, "поле $key");
        return $value;
    }

    /** @param array<string, mixed> $data */
    protected static function intAt(array $data, string $key): int
    {
        $value = $data[$key] ?? null;
        self::assertIsInt($value, "поле $key");
        return $value;
    }

    /** @param array<string, mixed> $data */
    protected static function boolAt(array $data, string $key): bool
    {
        $value = $data[$key] ?? null;
        self::assertIsBool($value, "поле $key");
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected static function arrAt(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        self::assertIsArray($value, "поле $key");
        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    protected static function listAt(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        self::assertIsArray($value, "поле $key");
        /** @var list<array<string, mixed>> $value */
        return array_values($value);
    }
}
