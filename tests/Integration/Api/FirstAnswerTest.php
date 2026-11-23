<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

use Iq\Http\Response;
use Iq\Test\FirstQuestionToken;
use Iq\Test\Generator;

/** POST /api/sessions с полем first: прохождение создаётся в момент первого ответа на задание с главной. */
final class FirstAnswerTest extends ApiTestCase
{
    private const int SEED = 1_234_567_890_123;

    private function token(int $seed = self::SEED): string
    {
        return $this->app->get(FirstQuestionToken::class)->issue($seed);
    }

    /** @param array<string, mixed> $first */
    private function create(array $first): Response
    {
        return $this->send('POST', '/api/sessions', ['first' => $first]);
    }

    private function sessions(): int
    {
        return count($this->db()->all('SELECT id FROM test_sessions'));
    }

    public function testFirstAnswerCreatesTheSessionFromTheTokenSeedWithTheAnswerApplied(): void
    {
        $this->freezeClock();
        $res = $this->create(['token' => $this->token(), 'option' => 2, 'ms' => 4321]);
        self::assertSame(201, $res->status);
        $state = $this->decode($res);
        $id = self::strAt($state, 'id');

        self::assertSame('started', $state['status']);
        self::assertSame(Generator::publicQuestions(Generator::build(self::SEED)), $state['questions'], 'те же задания, что обещал токен');
        self::assertSame(['q1' => 2], $state['answers']);
        self::assertSame(self::TRIAL_OFFER, $state['offer']);
        foreach (self::SECRET_KEYS as $key) {
            self::assertStringNotContainsString($key, $res->body);
        }

        self::assertSame($this->currentProfile(), $this->db()->one('SELECT profile_id FROM test_sessions WHERE id = ?', [$id])['profile_id'] ?? null);
        self::assertSame(['ms_active' => 4321, 'answers_count' => 1], $this->db()->one('SELECT ms_active, answers_count FROM question_timings WHERE session_id = ? AND question_id = ?', [$id, 'q1']));
        self::assertSame([['name' => 'quiz_start']], $this->db()->all('SELECT name FROM events WHERE session_id = ?', [$id]));

        // Дальше — обычное прохождение: ответ сохранён на сервере, следующий вопрос отвечается как всегда.
        self::assertSame(['q1' => 2], $this->state($id)['answers']);
        $next = $this->send('PUT', "/api/sessions/$id/answers/q2", ['option' => 0]);
        self::assertSame(['answered' => 2, 'total' => 30], $this->decode($next));
    }

    public function testMsIsOptionalAndRounded(): void
    {
        $id = self::strAt($this->decode($this->create(['token' => $this->token(), 'option' => 0])), 'id');
        self::assertSame(['ms_active' => 0, 'answers_count' => 1], $this->db()->one('SELECT ms_active, answers_count FROM question_timings WHERE session_id = ?', [$id]));
        $id = self::strAt($this->decode($this->create(['token' => $this->token(), 'option' => 0, 'ms' => 1500.6])), 'id');
        self::assertSame(['ms_active' => 1501, 'answers_count' => 1], $this->db()->one('SELECT ms_active, answers_count FROM question_timings WHERE session_id = ?', [$id]));
    }

    public function testTamperedForeignOrExpiredTokenIs422AndNothingIsCreated(): void
    {
        $clock = $this->freezeClock();
        $token = $this->token();
        $tampered = substr($token, 0, 30) . ($token[30] === 'A' ? 'B' : 'A') . substr($token, 31);
        foreach ([$tampered, 'garbage', str_repeat('A', 76)] as $bad) {
            $this->assertError($this->create(['token' => $bad, 'option' => 0]), 422, 'Задание устарело, обновите страницу');
        }
        $clock->advance('+24 hours 1 second');
        $this->assertError($this->create(['token' => $token, 'option' => 0]), 422, 'Задание устарело, обновите страницу');
        self::assertSame(0, $this->sessions());
        self::assertArrayNotHasKey($this->cookieName(), $this->cookies, 'отказ не выдаёт профиль');
    }

    public function testMalformedFirstIs422(): void
    {
        $token = $this->token();
        $cases = [
            [['first' => 'x'], 'Поле first: ожидался объект'],
            [['first' => [1, 2]], 'Поле first: ожидался объект'],
            [['first' => ['option' => 0]], 'Поле token: ожидалась строка до 200 символов'],
            [['first' => ['token' => str_repeat('A', 201), 'option' => 0]], 'Поле token: ожидалась строка до 200 символов'],
            [['first' => ['token' => $token]], 'Поле option: ожидалось целое от 0 до 9'],
            [['first' => ['token' => $token, 'option' => '1']], 'Поле option: ожидалось целое от 0 до 9'],
            [['first' => ['token' => $token, 'option' => 10]], 'Поле option: ожидалось целое от 0 до 9'],
            [['first' => ['token' => $token, 'option' => 0, 'ms' => 'soon']], 'Поле ms: ожидалось целое число миллисекунд'],
        ];
        foreach ($cases as [$body, $detail]) {
            $this->assertError($this->send('POST', '/api/sessions', $body), 422, $detail);
        }
        self::assertSame(0, $this->sessions());
    }

    public function testOptionBeyondTheQuestionIs422(): void
    {
        $count = count(Generator::build(self::SEED)[0]['options']);
        $this->assertError($this->create(['token' => $this->token(), 'option' => $count]), 422, 'Нет такого вопроса или варианта');
        self::assertSame(0, $this->sessions());
    }

    public function testNullFirstMeansAPlainSession(): void
    {
        $res = $this->send('POST', '/api/sessions', ['first' => null]);
        self::assertSame(201, $res->status);
        self::assertStringContainsString('"answers":{}', $res->body);
    }

    public function testReplayingATokenCreatesAnotherSessionWithTheSameQuestions(): void
    {
        // Задокументированное поведение: одноразовость не хранится, повтор даёт ещё одно прохождение
        // с теми же заданиями и не раскрывает верных ответов.
        $token = $this->token();
        $a = $this->decode($this->create(['token' => $token, 'option' => 0]));
        $b = $this->decode($this->create(['token' => $token, 'option' => 1]));
        self::assertNotSame($a['id'], $b['id']);
        self::assertSame($a['questions'], $b['questions']);
        self::assertSame(['q1' => 1], $b['answers']);
    }
}
