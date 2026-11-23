<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

/** GET /api/sessions/{id}/result: форма ответа, порядок категорий, история профиля. */
final class ResultTest extends ApiTestCase
{
    private const RESULT_KEYS = [
        'breakdown', 'correct', 'duration_sec', 'figures', 'history', 'insights', 'iq',
        'level', 'margin', 'percentile', 'review', 'subscription', 'total',
    ];

    private const REVIEW_KEYS = [
        'category', 'difficulty', 'explain', 'figure', 'is_correct', 'n', 'prompt', 'right', 'series', 'your',
    ];

    public function testResultHasTheDocumentedShape(): void
    {
        $id = self::idOf($this->paidSession(true));
        $res = $this->send('GET', "/api/sessions/$id/result");
        self::assertSame(200, $res->status);
        $result = $this->decode($res);

        $keys = array_keys($result);
        sort($keys);
        self::assertSame(self::RESULT_KEYS, $keys);

        $percentile = self::intAt($result, 'percentile');
        self::assertGreaterThanOrEqual(1, $percentile);
        self::assertLessThanOrEqual(99, $percentile);
        self::assertSame(30, $result['total']);
        self::assertSame(30, $result['correct']);
        self::assertIsInt($result['duration_sec']);
        self::assertIsArray($result['insights']);

        $level = self::arrAt($result, 'level');
        self::assertArrayHasKey('title', $level);
        self::assertArrayHasKey('text', $level);

        self::assertTrue(self::boolAt(self::arrAt($result, 'subscription'), 'active'));
        self::assertSame(\Iq\Result\Figures::nearest(self::intAt($result, 'iq')), $result['figures']);
        self::assertCount(3, self::listAt($result, 'figures'));
    }

    public function testBreakdownHasFourCategoriesInDocumentedOrder(): void
    {
        $id = self::idOf($this->paidSession(true));
        $breakdown = self::listAt($this->decode($this->send('GET', "/api/sessions/$id/result")), 'breakdown');

        self::assertSame(['pattern', 'num', 'logic', 'verbal'], array_column($breakdown, 'key'));
        self::assertSame(array_values(self::CATEGORY_TITLES), array_column($breakdown, 'title'));
        foreach ($breakdown as $row) {
            self::assertSame(['correct', 'key', 'title', 'total'], self::sortedKeys($row));
        }
    }

    public function testReviewListsAllThirtyQuestionsWithTheDocumentedFields(): void
    {
        $id = self::idOf($this->paidSession(true));
        $review = self::listAt($this->decode($this->send('GET', "/api/sessions/$id/result")), 'review');

        self::assertSame(range(1, 30), array_column($review, 'n'));
        foreach ($review as $item) {
            self::assertSame(self::REVIEW_KEYS, self::sortedKeys($item));
            self::assertTrue($item['is_correct']);
        }
    }

    public function testResultViewIsRecordedOnEveryOpen(): void
    {
        $id = self::idOf($this->paidSession(true));
        self::assertSame(200, $this->send('GET', "/api/sessions/$id/result")->status);
        self::assertSame(200, $this->send('GET', "/api/sessions/$id/result")->status);
        self::assertSame(2, $this->eventCount('result_view', $id));
    }

    public function testHistoryListsEveryFinishedAttemptOfTheProfileInOrder(): void
    {
        // Все прохождения — из одного браузера, то есть одного профиля (cookie).
        $first = $this->paidSession(true);
        $firstId = self::idOf($first);
        $firstIq = self::intAt($this->decode($this->send('GET', "/api/sessions/$firstId/result")), 'iq');

        $secondState = $this->finishedSession(false);
        $secondId = self::idOf($secondState);
        self::assertTrue(self::boolAt($secondState, 'access'), 'подписка покрывает пересдачу: paywall не показывается');

        $unfinished = self::idOf($this->createSession());

        $result = $this->decode($this->send('GET', "/api/sessions/$secondId/result"));
        $history = self::listAt($result, 'history');
        self::assertSame([$firstId, $secondId], array_column($history, 'id'));
        self::assertSame([false, true], array_column($history, 'current'));
        self::assertSame($firstIq, $history[0]['iq']);
        self::assertGreaterThan(self::intAt($result, 'iq'), $firstIq, 'верные ответы дают больше, чем неверные');
        self::assertNotContains($unfinished, array_column($history, 'id'));
    }

    public function testResultOfUnknownSessionIs404(): void
    {
        $this->assertError($this->send('GET', '/api/sessions/nope/result'), 404, 'Тест не найден');
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function sortedKeys(array $row): array
    {
        $keys = array_keys($row);
        sort($keys);
        return $keys;
    }
}
