<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

/** POST/GET /api/sessions и PUT answers: создание, состояние, ответы, границы ввода. */
final class SessionsTest extends ApiTestCase
{
    public function testCreateReturns201WithNewStartedSessionAndThirtyQuestions(): void
    {
        $res = $this->send('POST', '/api/sessions');
        self::assertSame(201, $res->status);
        $state = $this->decode($res);

        self::assertMatchesRegularExpression(self::UUID_V4, self::strAt($state, 'id'));
        self::assertArrayNotHasKey('profile_id', $state, 'профиль живёт только в HttpOnly-cookie');
        self::assertSame('started', self::strAt($state, 'status'));
        self::assertCount(30, self::listAt($state, 'questions'));
        // Пустой словарь ответов — именно объект {}, а не массив []: так написано в контракте.
        self::assertStringContainsString('"answers":{}', $res->body);
        self::assertNull($state['subscription']);
        self::assertFalse(self::boolAt($state, 'access'));
        self::assertNull($state['email']);
        self::assertNull($state['lead_email']);
        self::assertArrayNotHasKey('preview', $state, 'превью — только у завершённого теста');
        self::assertSame(self::TRIAL_OFFER, $state['offer']);
        self::assertSame(self::PLAN, $state['plan']);
    }

    public function testCreateWithoutCookieIssuesANewProfile(): void
    {
        $id = self::idOf($this->createSession());
        self::assertSame($this->currentProfile(), $this->storedProfile($id));
    }

    public function testProfileIdFromTheBodyIsIgnored(): void
    {
        // Раньше профиль присылал клиент — и мог назвать чужой. Теперь поле принимается, но не используется.
        $victim = '6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b';
        foreach ([$victim, 'garbage', null] as $claimed) {
            $this->newBrowser();
            $res = $this->send('POST', '/api/sessions', ['profile_id' => $claimed]);
            self::assertSame(201, $res->status);
            $stored = $this->storedProfile(self::idOf($this->decode($res)));
            self::assertNotSame($victim, $stored);
            self::assertMatchesRegularExpression(self::UUID_V4, $stored);
            self::assertSame($this->currentProfile(), $stored);
        }
    }

    public function testExistingCookieProfileIsReusedEvenIfTheBodyNamesAnother(): void
    {
        $first = self::idOf($this->createSession());
        $res = $this->send('POST', '/api/sessions', ['profile_id' => '6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b']);
        self::assertSame(201, $res->status);
        self::assertSame($this->storedProfile($first), $this->storedProfile(self::idOf($this->decode($res))));
    }

    private function storedProfile(string $sessionId): string
    {
        $row = $this->db()->one('SELECT profile_id FROM test_sessions WHERE id = ?', [$sessionId]);
        self::assertNotNull($row);
        return self::strAt($row, 'profile_id');
    }

    public function testQuestionsDoNotLeakAnswersOrDifficulty(): void
    {
        $res = $this->send('POST', '/api/sessions');
        self::assertSame(201, $res->status);
        foreach (self::SECRET_KEYS as $key) {
            self::assertStringNotContainsString($key, $res->body, "в ответе не должно быть $key");
        }
    }

    public function testQuestionsAreNumberedQ1ToQ30WithCategoriesFromTheContract(): void
    {
        $questions = self::listAt($this->createSession(), 'questions');
        self::assertSame(
            array_map(static fn (int $n): string => "q$n", range(1, 30)),
            array_column($questions, 'id'),
        );
        foreach ($questions as $question) {
            self::assertContains($question['category'], array_values(self::CATEGORY_TITLES));
        }
    }

    public function testEachAttemptGetsNewQuestions(): void
    {
        $first = self::listAt($this->createSession(), 'questions');
        $second = self::listAt($this->createSession(), 'questions');
        self::assertNotSame($first, $second);
    }

    public function testGetSessionReturnsTheStateWithSavedAnswers(): void
    {
        $id = self::idOf($this->createSession());
        self::assertSame(200, $this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 0])->status);

        $state = $this->state($id);
        self::assertSame(['q1' => 0], $state['answers']);
        self::assertSame($id, self::strAt($state, 'id'));
    }

    public function testUnknownSessionIs404(): void
    {
        $this->assertError($this->send('GET', '/api/sessions/nope'), 404, 'Тест не найден');
        $this->assertError(
            $this->send('GET', '/api/sessions/00000000-0000-4000-8000-000000000000'),
            404,
            'Тест не найден',
        );
    }

    public function testAnswerToUnknownSessionIs404(): void
    {
        $this->assertError(
            $this->send('PUT', '/api/sessions/nope/answers/q1', ['option' => 0]),
            404,
            'Тест не найден',
        );
    }

    public function testAnswerToUnknownQuestionIs422(): void
    {
        $id = self::idOf($this->createSession());
        $this->assertError(
            $this->send('PUT', "/api/sessions/$id/answers/zzz", ['option' => 0]),
            422,
            'Нет такого вопроса или варианта',
        );
    }

    public function testAnswerWithOptionBeyondQuestionOptionsIs422(): void
    {
        $id = self::idOf($this->createSession());
        $key = $this->answerKey($id)[0];
        $this->assertError(
            $this->send('PUT', "/api/sessions/$id/answers/{$key['id']}", ['option' => $key['options']]),
            422,
            'Нет такого вопроса или варианта',
        );
    }

    public function testAnswerOutsideZeroToNineIsRejectedWith422(): void
    {
        $id = self::idOf($this->createSession());
        self::assertSame(422, $this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 10])->status);
        self::assertSame(422, $this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => -1])->status);
    }

    public function testAnswerCanBeChangedAndProgressStaysAtOneQuestion(): void
    {
        $id = self::idOf($this->createSession());

        $first = $this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 0]);
        self::assertSame(['answered' => 1, 'total' => 30], $this->decode($first));

        $changed = $this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 1]);
        self::assertSame(['answered' => 1, 'total' => 30], $this->decode($changed));
        self::assertSame(['q1' => 1], $this->state($id)['answers']);
    }

    public function testAnsweredCountGrowsWithEachNewQuestion(): void
    {
        $id = self::idOf($this->createSession());
        self::assertSame(['answered' => 1, 'total' => 30], $this->decode($this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 0])));
        self::assertSame(['answered' => 2, 'total' => 30], $this->decode($this->send('PUT', "/api/sessions/$id/answers/q2", ['option' => 0])));
    }
}
