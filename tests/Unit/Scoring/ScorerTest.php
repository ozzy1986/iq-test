<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Scoring;

use Iq\Scoring\Scorer;
use PHPUnit\Framework\TestCase;

/**
 * Эталон — Python-версия: tests/fixtures/scoring.json и questions.json (см. tools/export_fixtures.py).
 *
 * @phpstan-import-type QuestionData from \Iq\Test\Categories
 */
final class ScorerTest extends TestCase
{
    /** @return array<array-key, mixed> */
    private static function load(string $name): array
    {
        $raw = file_get_contents(dirname(__DIR__, 2) . '/fixtures/' . $name);
        self::assertIsString($raw);
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        return $data;
    }

    /**
     * В эталоне у заданий только число вариантов; подставляем столько же заглушек.
     *
     * @param array<array-key, mixed> $q
     * @return QuestionData
     */
    private static function question(array $q): array
    {
        self::assertIsString($q['id']);
        self::assertIsString($q['kind']);
        self::assertIsString($q['cat']);
        self::assertIsInt($q['difficulty']);
        self::assertIsInt($q['options']);
        self::assertIsInt($q['correct']);
        $options = [];
        for ($i = 0; $i < $q['options']; $i++) {
            $options[] = ['text' => "o$i"];
        }
        return [
            'id' => $q['id'], 'kind' => $q['kind'], 'cat' => $q['cat'], 'difficulty' => $q['difficulty'],
            'prompt' => '', 'options' => $options, 'correct' => $q['correct'], 'explain' => '',
        ];
    }

    /** @return iterable<string, array{array<array-key, mixed>}> */
    public static function cases(): iterable
    {
        $data = self::load('scoring.json');
        self::assertIsArray($data['cases']);
        foreach ($data['cases'] as $i => $case) {
            self::assertIsArray($case);
            yield "case $i" => [$case];
        }
    }

    /** @param array<array-key, mixed> $case */
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testMatchesPython(array $case): void
    {
        self::assertIsArray($case['questions']);
        self::assertIsArray($case['answers']);
        $questions = [];
        foreach ($case['questions'] as $q) {
            self::assertIsArray($q);
            $questions[] = self::question($q);
        }
        $calibrated = $case['calibrated'];
        if ($calibrated !== null) {
            self::assertIsArray($calibrated);
            /** @var array<string, int|float> $calibrated */
        }

        [$theta, $spread] = Scorer::estimate($questions, $case['answers'], $calibrated);
        self::assertIsNumeric($case['theta']);
        self::assertIsNumeric($case['spread']);
        self::assertEqualsWithDelta($case['theta'], $theta, 1e-9);
        self::assertEqualsWithDelta($case['spread'], $spread, 1e-9);

        $result = Scorer::score($questions, $case['answers'], $calibrated);
        self::assertSame($case['result'], $result);
        self::assertSame(array_keys($case['result']['breakdown']), array_keys($result['breakdown']));
        self::assertSame($case['level'], Scorer::levelFor($result['iq']));

        self::assertIsInt($case['duration_sec']);
        self::assertSame(
            $case['insights'],
            Scorer::insights($result['breakdown'], $case['duration_sec'], $result['total']),
        );
    }

    public function testPercentilesMatchPythonForEveryIq(): void
    {
        $percentiles = self::load('scoring.json')['percentiles'];
        self::assertIsArray($percentiles);
        self::assertCount(121, $percentiles);
        foreach ($percentiles as $iq => $expected) {
            self::assertSame($expected, Scorer::percentileOf((int)$iq), "iq $iq");
        }
    }

    public function testErfKnownValues(): void
    {
        self::assertSame(0.0, Scorer::erf(0.0));
        self::assertEqualsWithDelta(0.8427007929497149, Scorer::erf(1.0), 1e-15);
        self::assertEqualsWithDelta(-0.9953222650189527, Scorer::erf(-2.0), 1e-15);
        self::assertSame(1.0, Scorer::erf(10.0));
    }

    public function testLevels(): void
    {
        self::assertSame('Очень высокий', Scorer::levelFor(130)['title']);
        self::assertSame('Высокий', Scorer::levelFor(129)['title']);
        self::assertSame('Выше среднего', Scorer::levelFor(110)['title']);
        self::assertSame('Средний', Scorer::levelFor(90)['title']);
        self::assertSame('Ниже среднего', Scorer::levelFor(89)['title']);
        self::assertSame('Ниже среднего', Scorer::levelFor(0)['title']);
        // Как AssertionError("unreachable") в Python: ниже нуля IQ не бывает.
        $this->expectException(\LogicException::class);
        Scorer::levelFor(-5);
    }

    public function testInsightsTieTakesFirstCategory(): void
    {
        $breakdown = [
            'pattern' => ['correct' => 1, 'total' => 2],
            'num' => ['correct' => 1, 'total' => 2],
            'logic' => ['correct' => 1, 'total' => 2],
            'verbal' => ['correct' => 1, 'total' => 2],
        ];
        // best == worst == pattern: только сильная сторона и темп.
        $out = Scorer::insights($breakdown, 300, 30);
        self::assertCount(2, $out);
        self::assertStringStartsWith('Вы легко замечаете визуальные', $out[0]);
    }

    public function testReviewMatchesPython(): void
    {
        $data = self::load('questions.json');
        self::assertIsArray($data['tests']);
        self::assertIsArray($data['review']);
        $questions = $data['tests'][0];
        self::assertIsArray($questions);
        $answers = [];
        foreach ($data['review'] as $i => $item) {
            self::assertIsArray($item);
            $q = $questions[$i];
            self::assertIsArray($q);
            self::assertIsString($q['id']);
            self::assertIsArray($q['options']);
            if ($item['your'] !== null) {
                $idx = array_search($item['your'], $q['options'], true);
                self::assertIsInt($idx, "вариант ответа в вопросе $i");
                $answers[$q['id']] = $idx;
            }
        }
        /** @var list<QuestionData> $questions */
        self::assertSame($data['review'], Scorer::review($questions, $answers));
    }

    public function testScoreIsFast(): void
    {
        $cases = self::load('scoring.json')['cases'];
        self::assertIsArray($cases);
        $case = $cases[0];
        self::assertIsArray($case);
        self::assertIsArray($case['questions']);
        $questions = [];
        foreach ($case['questions'] as $q) {
            self::assertIsArray($q);
            $questions[] = self::question($q);
        }
        Scorer::score($questions, []);
        $start = hrtime(true);
        for ($i = 0; $i < 50; $i++) {
            Scorer::score($questions, []);
        }
        $ms = (hrtime(true) - $start) / 1e6 / 50;
        self::assertLessThan(5.0, $ms, "score() занял $ms мс");
    }
}
