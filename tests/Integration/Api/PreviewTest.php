<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

/**
 * Бесплатная часть результата в SessionState (фаза 6): что именно видно без подписки и что не видно никогда.
 * Платные данные — только в GET /result; здесь проверяется, что они не утекают в состояние прохождения.
 */
final class PreviewTest extends ApiTestCase
{
    private const STATE_KEYS = ['access', 'answers', 'email', 'id', 'lead_email', 'offer', 'plan', 'preview', 'questions', 'status', 'subscription'];

    private const PREVIEW_KEYS = ['answered', 'categories', 'duration_sec', 'iq', 'level', 'margin', 'percentile', 'teaser', 'total'];

    /**
     * Проходит тест, отвечая верно только на задания категории $strong.
     *
     * @return array<string, mixed>
     */
    private function finishedStrongIn(string $strong): array
    {
        $id = self::idOf($this->createSession());
        $row = $this->db()->one('SELECT questions FROM test_sessions WHERE id = ?', [$id]);
        self::assertNotNull($row);
        /** @var list<array{id: string, cat: string, correct: int, options: list<mixed>}> $questions */
        $questions = json_decode(self::strAt($row, 'questions'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($questions as $q) {
            $option = $q['cat'] === $strong ? $q['correct'] : ($q['correct'] + 1) % count($q['options']);
            self::assertSame(200, $this->send('PUT', "/api/sessions/$id/answers/{$q['id']}", ['option' => $option])->status);
        }
        $res = $this->finish($id);
        self::assertSame(200, $res->status);
        return $this->decode($res);
    }

    public function testStartedStateHasNoPreviewAndNoScore(): void
    {
        $res = $this->send('POST', '/api/sessions');
        self::assertSame(201, $res->status);
        self::assertArrayNotHasKey('preview', $this->decode($res));
        self::assertStringNotContainsString('"iq"', $res->body);
        self::assertStringNotContainsString('"teaser"', $res->body);
    }

    public function testFinishedStateHasExactlyTheFreePreview(): void
    {
        $state = $this->finishedStrongIn('verbal');
        self::assertSame(self::STATE_KEYS, self::sortedKeys($state));
        $preview = self::arrAt($state, 'preview');
        self::assertSame(self::PREVIEW_KEYS, self::sortedKeys($preview));

        self::assertSame(30, $preview['answered']);
        self::assertSame(30, $preview['total']);
        self::assertSame(array_values(self::CATEGORY_TITLES), $preview['categories']);
        self::assertIsInt($preview['duration_sec']);
        self::assertIsInt($preview['iq']);
        self::assertIsInt($preview['margin']);
        $percentile = self::intAt($preview, 'percentile');
        self::assertGreaterThanOrEqual(1, $percentile);
        self::assertLessThanOrEqual(99, $percentile);
        self::assertSame(['text', 'title'], self::sortedKeys(self::arrAt($preview, 'level')));
        self::assertSame(
            ['key' => 'verbal', 'title' => 'Вербальная логика', 'correct' => 5, 'total' => 5],
            $preview['teaser'],
        );
    }

    public function testPreviewMatchesThePaidResultScore(): void
    {
        $finished = $this->finishedStrongIn('logic');
        $id = self::idOf($finished);
        $preview = self::arrAt($finished, 'preview');
        self::assertSame(200, $this->checkout($id)->status);
        $result = $this->decode($this->send('GET', "/api/sessions/$id/result"));

        foreach (['iq', 'margin', 'percentile', 'level', 'duration_sec'] as $key) {
            self::assertArrayHasKey($key, $preview);
            self::assertSame($result[$key], $preview[$key], $key);
        }
        $rows = array_column(self::listAt($result, 'breakdown'), null, 'key');
        self::assertEquals($rows['logic'], self::arrAt($preview, 'teaser'), 'тизер — та же строка, что в платной разбивке');
    }

    public function testTieGoesToTheEarlierCategory(): void
    {
        // Все ответы неверны: у всех категорий доля 0 — тизер берёт первую по порядку.
        $teaser = self::arrAt(self::arrAt($this->finishedSession(false), 'preview'), 'teaser');
        self::assertSame(['key' => 'pattern', 'title' => 'Визуальные паттерны', 'correct' => 0, 'total' => 12], $teaser);

        // Все верны: снова равенство (доля 1) — снова первая.
        $teaser = self::arrAt(self::arrAt($this->finishedSession(true), 'preview'), 'teaser');
        self::assertSame('pattern', $teaser['key']);
    }

    public function testUnpaidStateJsonLeaksNothingElseAboutTheResult(): void
    {
        $state = $this->finishedStrongIn('num');
        $id = self::idOf($state);
        $json = $this->send('GET', "/api/sessions/$id")->body;

        foreach (['pattern', 'logic', 'verbal'] as $other) {
            self::assertStringNotContainsString("\"$other\"", $json, "разбивка категории $other только в платном отчёте");
        }
        self::assertSame(1, substr_count($json, '"correct":'), 'число верных — только у тизера');
        $secrets = ['"right"', '"explain"', '"your"', '"is_correct"', '"insights"', '"review"', '"history"',
            '"breakdown"', '"difficulty"', '"kind"', '"cat"'];
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
    }

    public function testResultStaysPaidWhilePreviewIsFree(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $this->assertError($this->send('GET', "/api/sessions/$id/result"), 402, 'Результат доступен по подписке');
    }

    public function testSubscriptionDoesNotWidenTheState(): void
    {
        $before = $this->finishedStrongIn('num');
        $id = self::idOf($before);
        self::assertSame(200, $this->checkout($id)->status);
        $after = $this->state($id);

        self::assertTrue(self::boolAt($after, 'access'));
        self::assertSame(self::STATE_KEYS, self::sortedKeys($after));
        self::assertSame($before['preview'], $after['preview'], 'с подпиской превью то же самое');
        self::assertStringNotContainsString('"breakdown"', $this->send('GET', "/api/sessions/$id")->body);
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
