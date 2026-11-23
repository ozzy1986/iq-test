<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

use Iq\Analytics\VisitorCookie;

/** docs/analytics.md, §4 (время на вопрос) и §1 (прохождение ↔ посетитель). */
final class QuestionTimingTest extends ApiTestCase
{
    private const string VISITOR = '6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b';

    /** @param array<string, mixed> $body */
    private function answer(string $sessionId, string $qid, array $body): int
    {
        return $this->send('PUT', "/api/sessions/$sessionId/answers/$qid", $body)->status;
    }

    /** @return array<string, mixed>|null */
    private function timing(string $sessionId, string $qid): ?array
    {
        return $this->db()->one('SELECT ms_active, answers_count FROM question_timings WHERE session_id = ? AND question_id = ?', [$sessionId, $qid]);
    }

    public function testMsIsAddedUpAndAnswersAreCounted(): void
    {
        $id = self::idOf($this->createSession());
        self::assertSame(200, $this->answer($id, 'q1', ['option' => 0, 'ms' => 4200]));
        self::assertSame(['ms_active' => 4200, 'answers_count' => 1], $this->timing($id, 'q1'));
        self::assertSame(200, $this->answer($id, 'q1', ['option' => 1, 'ms' => 800]));
        self::assertSame(['ms_active' => 5000, 'answers_count' => 2], $this->timing($id, 'q1'));
        self::assertNull($this->timing($id, 'q2'));
    }

    public function testWithoutMsOnlyTheCounterGrowsAndOldClientsWork(): void
    {
        $id = self::idOf($this->createSession());
        $res = $this->send('PUT', "/api/sessions/$id/answers/q3", ['option' => 0]);
        self::assertSame(['answered' => 1, 'total' => 30], $this->decode($res));
        self::assertSame(['ms_active' => 0, 'answers_count' => 1], $this->timing($id, 'q3'));
        $this->answer($id, 'q3', ['option' => 0, 'ms' => null]);
        self::assertSame(['ms_active' => 0, 'answers_count' => 2], $this->timing($id, 'q3'));
    }

    public function testMsIsClampedToZeroTenMinutes(): void
    {
        $id = self::idOf($this->createSession());
        $this->answer($id, 'q1', ['option' => 0, 'ms' => 99_999_999]);
        self::assertSame(['ms_active' => 600_000, 'answers_count' => 1], $this->timing($id, 'q1'));
        $this->answer($id, 'q2', ['option' => 0, 'ms' => -5]);
        self::assertSame(['ms_active' => 0, 'answers_count' => 1], $this->timing($id, 'q2'));
        $this->answer($id, 'q4', ['option' => 0, 'ms' => 1234.6]);
        self::assertSame(['ms_active' => 1235, 'answers_count' => 1], $this->timing($id, 'q4'), 'дробное округляется');
    }

    public function testNonNumericMsIs422AndTheAnswerIsNotSaved(): void
    {
        $id = self::idOf($this->createSession());
        foreach (['5000', true, [1]] as $ms) {
            $res = $this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 0, 'ms' => $ms]);
            $this->assertError($res, 422, 'Поле ms: ожидалось целое число миллисекунд');
        }
        self::assertSame([], $this->state($id)['answers']);
        self::assertNull($this->timing($id, 'q1'));
    }

    public function testRejectedAnswerDoesNotCountTime(): void
    {
        $id = self::idOf($this->createSession());
        self::assertSame(422, $this->answer($id, 'q99', ['option' => 0, 'ms' => 1000]));
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM question_timings'));
    }

    public function testTimingsGoAwayWithTheSession(): void
    {
        $id = self::idOf($this->createSession());
        $this->answer($id, 'q1', ['option' => 0, 'ms' => 100]);
        $this->db()->run('DELETE FROM test_sessions WHERE id = ?', [$id]);
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM question_timings'));
    }

    public function testSessionRemembersTheVisitorFromTheCookie(): void
    {
        $this->cookies[$this->app->get(VisitorCookie::class)->name()] = self::VISITOR;
        $id = self::idOf($this->createSession());
        self::assertSame(['visitor_id' => self::VISITOR], $this->db()->one('SELECT visitor_id FROM test_sessions WHERE id = ?', [$id]));
    }

    public function testSessionWithoutOrWithInvalidVisitorCookieHasNoVisitor(): void
    {
        $a = self::idOf($this->createSession());
        $this->cookies[$this->app->get(VisitorCookie::class)->name()] = 'nope';
        $b = self::idOf($this->createSession());
        self::assertSame(2, $this->countRows('SELECT COUNT(*) AS n FROM test_sessions WHERE visitor_id IS NULL AND id IN (?, ?)', [$a, $b]));
    }
}
