<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

/** Сквозная воронка: тест → завершение → paywall → оплата → результат → отмена. */
final class FunnelTest extends ApiTestCase
{
    public function testFullFunnelFromQuizToPaidResultAndCanceledSubscription(): void
    {
        $id = self::idOf($this->createSession());
        $this->answerAll($id, true);

        $finishRes = $this->finish($id);
        self::assertSame(200, $finishRes->status);
        $finished = $this->decode($finishRes);
        self::assertSame('finished', self::strAt($finished, 'status'));
        self::assertFalse(self::boolAt($finished, 'access'));
        self::assertStringNotContainsString('"review"', $finishRes->body, 'до оплаты разбор на клиент не уходит');
        self::assertStringNotContainsString('"breakdown"', $finishRes->body, 'до оплаты разбивка на клиент не уходит');
        self::assertSame(self::TRIAL_OFFER, $finished['offer']);
        $preview = self::arrAt($finished, 'preview');
        self::assertSame(30, $preview['answered']);
        self::assertSame(30, $preview['total']);
        self::assertSame(array_values(self::CATEGORY_TITLES), $preview['categories']);
        self::assertGreaterThanOrEqual(135, self::intAt($preview, 'iq'), 'IQ — в бесплатном превью');

        self::assertSame(402, $this->send('GET', "/api/sessions/$id/result")->status);
        self::assertSame(409, $this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 0])->status);
        self::assertSame(422, $this->checkout($id, 'not-an-email')->status);

        $paidRes = $this->checkout($id, ' User@Example.com ');
        self::assertSame(200, $paidRes->status);
        $paid = $this->decode($paidRes);
        self::assertTrue(self::boolAt($paid, 'access'));
        $subscription = self::arrAt($paid, 'subscription');
        self::assertSame('active', $subscription['status']);
        self::assertTrue($subscription['trial'], 'первая оплата — пробные 7 дней за 29 ₽');
        self::assertSame(self::FULL_OFFER, $paid['offer'], 'второй раз пробный период не предлагается');
        self::assertSame('user@example.com', $paid['email']);

        self::assertSame(200, $this->checkout($id, 'user@example.com')->status, 'повтор оплаты безопасен');

        $result = $this->decode($this->send('GET', "/api/sessions/$id/result"));
        self::assertGreaterThanOrEqual(135, self::intAt($result, 'iq'));
        self::assertSame(99, $result['percentile']);
        self::assertSame(30, $result['correct']);
        $margin = self::intAt($result, 'margin');
        self::assertGreaterThanOrEqual(3, $margin);
        self::assertLessThanOrEqual(10, $margin);
        $review = self::listAt($result, 'review');
        self::assertCount(30, $review);
        self::assertSame(array_fill(0, 30, true), array_column($review, 'is_correct'));
        self::assertSame([true], array_column(self::listAt($result, 'history'), 'current'));

        $canceled = $this->decode($this->send('POST', "/api/sessions/$id/subscription/cancel"));
        self::assertSame('canceled', self::arrAt($canceled, 'subscription')['status']);
        self::assertTrue(self::boolAt($canceled, 'access'), 'доступ сохраняется до конца оплаченного периода');
        self::assertSame(200, $this->send('GET', "/api/sessions/$id/result")->status);
    }

    public function testCannotFinishUntilEveryQuestionIsAnswered(): void
    {
        $id = self::idOf($this->createSession());
        self::assertSame(200, $this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 0])->status);
        $this->assertError($this->finish($id), 409, 'Ответьте на все вопросы');
    }

    public function testFinishIsIdempotentAndRecordsOneFinishEvent(): void
    {
        $id = self::idOf($this->createSession());
        $this->answerAll($id, true);

        $first = $this->decode($this->finish($id));
        $second = $this->decode($this->finish($id));
        self::assertSame($first, $second);
        self::assertSame(1, $this->eventCount('quiz_finish', $id));
    }

    public function testFinishedStateExposesPreviewWithDurationAndTotals(): void
    {
        $state = $this->finishedSession(true);
        $preview = self::arrAt($state, 'preview');
        self::assertIsInt($preview['duration_sec']);
        self::assertGreaterThanOrEqual(0, $preview['duration_sec']);
        self::assertSame(30, $preview['answered']);
        self::assertSame(30, $preview['total']);
        self::assertSame(array_values(self::CATEGORY_TITLES), $preview['categories']);
    }

    public function testAnsweringAfterFinishIs409(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $this->assertError(
            $this->send('PUT', "/api/sessions/$id/answers/q1", ['option' => 0]),
            409,
            'Тест уже завершён',
        );
    }

    public function testResultBeforeFinishIs409(): void
    {
        $id = self::idOf($this->createSession());
        $this->assertError($this->send('GET', "/api/sessions/$id/result"), 409, 'Тест ещё не завершён');
    }

    public function testResultBeforePaymentIs402(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $this->assertError(
            $this->send('GET', "/api/sessions/$id/result"),
            402,
            'Результат доступен по подписке',
        );
    }

    public function testCheckoutBeforeFinishIs409(): void
    {
        $id = self::idOf($this->createSession());
        $this->assertError($this->checkout($id), 409, 'Сначала завершите тест');
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM payments WHERE session_id = ?', [$id]));
    }

    public function testAllWrongAnswersGiveLowScoreAndBelowAverageLevel(): void
    {
        $id = self::idOf($this->finishedSession(false));
        self::assertSame(200, $this->checkout($id)->status);

        $result = $this->decode($this->send('GET', "/api/sessions/$id/result"));
        self::assertLessThan(70, self::intAt($result, 'iq'));
        self::assertSame(0, $result['correct']);
        self::assertSame('Ниже среднего', self::arrAt($result, 'level')['title']);
    }
}
