<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

use Iq\Identity\ProfileCookie;
use Iq\Infra\Config;
use Iq\Infra\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Профиль — только из подписанной cookie, прохождение — только владельцу.
 * Знать id прохождения (ссылку /t/<id>) недостаточно, чтобы читать, отвечать, платить или отменять подписку.
 */
final class IdentityTest extends ApiTestCase
{
    public function testCreateIssuesASignedHttpOnlyLaxCookie(): void
    {
        $res = $this->send('POST', '/api/sessions');
        self::assertSame(201, $res->status);
        $header = self::header($res, 'Set-Cookie');
        self::assertNotNull($header);
        $parts = array_map('trim', explode(';', $header));
        self::assertMatchesRegularExpression('/^__Host-iq_p=[0-9a-f-]{36}\.[A-Za-z0-9_-]{43}$/D', $parts[0]);
        self::assertContains('HttpOnly', $parts);
        self::assertContains('SameSite=Lax', $parts);
        self::assertContains('Path=/', $parts);
        self::assertContains('Max-Age=' . ProfileCookie::MAX_AGE, $parts);
        self::assertContains('Secure', $parts, 'тестовый origin — https');
    }

    public function testCookieIsNotSecureWhenTheSiteRunsOverHttp(): void
    {
        $config = $this->app->get(Config::class);
        $this->app->instance(Config::class, new Config($config->env, 'http://localhost:5173', $config->secret, $config->db, $config->root));

        $res = $this->send('POST', '/api/sessions');
        self::assertSame(201, $res->status);
        $header = self::header($res, 'Set-Cookie');
        self::assertNotNull($header);
        self::assertNotContains('Secure', array_map('trim', explode(';', $header)));
        self::assertStringStartsWith('iq_p=', $header, 'без Secure браузер отвергнет __Host-');
    }

    public function testExistingCookieIsReusedAndNotReissued(): void
    {
        $first = self::idOf($this->createSession());
        $profile = $this->currentProfile();

        $res = $this->send('POST', '/api/sessions');
        self::assertSame(201, $res->status);
        self::assertNull(self::header($res, 'Set-Cookie'), 'действующую cookie не перевыпускаем');
        self::assertSame($profile, $this->currentProfile());
        self::assertNotSame($first, self::idOf($this->decode($res)));
    }

    public function testForgedCookieIsReplacedByANewProfileOnCreate(): void
    {
        $victim = Uuid::v4();
        $this->cookies = [$this->cookieName() => $victim . '.' . str_repeat('A', 43)];
        $res = $this->send('POST', '/api/sessions');
        self::assertSame(201, $res->status);
        self::assertNotNull(self::header($res, 'Set-Cookie'));
        self::assertNotSame($victim, $this->currentProfile());
    }

    public function testOnlyCreateIssuesACookie(): void
    {
        foreach ([['GET', '/api/plan'], ['GET', '/api/sessions/' . Uuid::v4()], ['POST', '/api/events']] as [$method, $path]) {
            $res = $this->send($method, $path, $method === 'POST' ? ['name' => 'landing_view'] : null);
            self::assertNull(self::header($res, 'Set-Cookie'), "$method $path");
        }
        // Неудачное создание (некорректный JSON) профиля не выдаёт.
        $res = $this->rawRequest('POST', '/api/sessions', '{', [
            'origin' => $this->app->get(Config::class)->origin,
            'content-type' => 'application/json',
            'content-length' => '1',
        ]);
        self::assertSame(422, $res->status);
        self::assertNull(self::header($res, 'Set-Cookie'));
    }

    /** @return iterable<string, array{string, string, array<string, mixed>|null}> */
    public static function perSessionEndpoints(): iterable
    {
        yield 'состояние' => ['GET', '/api/sessions/{id}', null];
        yield 'ответ' => ['PUT', '/api/sessions/{id}/answers/q1', ['option' => 0]];
        yield 'завершение' => ['POST', '/api/sessions/{id}/finish', null];
        yield 'почта' => ['POST', '/api/sessions/{id}/lead', ['email' => 'thief@example.com']];
        yield 'оплата' => ['POST', '/api/sessions/{id}/checkout', ['email' => 'thief@example.com']];
        yield 'отмена подписки' => ['POST', '/api/sessions/{id}/subscription/cancel', null];
        yield 'результат' => ['GET', '/api/sessions/{id}/result', null];
    }

    /** @param array<string, mixed>|null $body */
    #[DataProvider('perSessionEndpoints')]
    public function testForeignCookieGetsTheSameNotFoundAsAMissingSession(string $method, string $path, ?array $body): void
    {
        $this->freezeClock();
        $id = self::idOf($this->paidSession(true));  // у владельца есть всё: завершённый тест и подписка

        $this->newBrowser();
        $this->createSession();  // у чужого браузера своя действующая cookie
        $before = $this->snapshot($id);
        $this->assertError($this->send($method, str_replace('{id}', $id, $path), $body), 404, 'Тест не найден');
        self::assertSame($before, $this->snapshot($id), 'чужой запрос ничего не изменил');
    }

    /** @param array<string, mixed>|null $body */
    #[DataProvider('perSessionEndpoints')]
    public function testNoCookieGetsNotFound(string $method, string $path, ?array $body): void
    {
        $id = self::idOf($this->finishedSession(true));
        $before = $this->snapshot($id);

        $this->newBrowser();
        $this->assertError($this->send($method, str_replace('{id}', $id, $path), $body), 404, 'Тест не найден');
        self::assertSame($before, $this->snapshot($id));
    }

    /** @param array<string, mixed>|null $body */
    #[DataProvider('perSessionEndpoints')]
    public function testForgedCookieForTheOwnersProfileGetsNotFound(string $method, string $path, ?array $body): void
    {
        $id = self::idOf($this->finishedSession(true));
        $owner = $this->currentProfile();

        // Профиль владельца известен (например, из старых ответов API), но подписи нет.
        $this->cookies = [$this->cookieName() => $owner . '.' . str_repeat('A', 43)];
        $this->assertError($this->send($method, str_replace('{id}', $id, $path), $body), 404, 'Тест не найден');
    }

    public function testSubscriptionBelongsToTheCookieProfile(): void
    {
        $this->freezeClock();
        $this->paidSession(true);

        // Тот же браузер: новое прохождение открыто без оплаты.
        $again = $this->finishedSession(true);
        self::assertTrue(self::boolAt($again, 'access'));
        self::assertSame(200, $this->send('GET', '/api/sessions/' . self::idOf($again) . '/result')->status);

        // Другой браузер: своего доступа нет, даже если прислать в теле чужой profile_id.
        $this->newBrowser();
        $res = $this->send('POST', '/api/sessions', ['profile_id' => $this->profileOfSession(self::idOf($again))]);
        $stranger = self::idOf($this->decode($res));
        $this->answerAll($stranger, true);
        $state = $this->decode($this->finish($stranger));
        self::assertFalse(self::boolAt($state, 'access'));
        $this->assertError($this->send('GET', "/api/sessions/$stranger/result"), 402, 'Результат доступен по подписке');
        self::assertSame(1, $this->countRows("SELECT COUNT(*) AS n FROM payments WHERE status = 'succeeded'"));
    }

    private function profileOfSession(string $id): string
    {
        $row = $this->db()->one('SELECT profile_id FROM test_sessions WHERE id = ?', [$id]);
        self::assertNotNull($row);
        return self::strAt($row, 'profile_id');
    }

    /** @return array<string, mixed> всё, что чужой запрос мог бы изменить */
    private function snapshot(string $id): array
    {
        return [
            'session' => $this->db()->one('SELECT status, answers, finished_at, email, lead_email FROM test_sessions WHERE id = ?', [$id]),
            'subscriptions' => $this->db()->all('SELECT status, canceled_at, current_period_end FROM subscriptions ORDER BY id'),
            'payments' => $this->countRows('SELECT COUNT(*) AS n FROM payments'),
            'events' => $this->db()->all('SELECT name, session_id FROM events ORDER BY id'),
        ];
    }
}
