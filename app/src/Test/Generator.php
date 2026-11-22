<?php

declare(strict_types=1);

namespace Iq\Test;

/**
 * Сборка теста: 30 заданий нарастающей сложности, новые при каждом прохождении (перенос app/generator.py).
 *
 * Числовые ряды и визуальные матрицы строятся по правилам со случайными параметрами,
 * вербальные и логические задания берутся из банка. Правильные ответы и пояснения хранятся
 * вместе с прохождением на сервере и клиенту не отдаются.
 *
 * @phpstan-import-type QuestionData from Categories
 * @phpstan-import-type FigQuestion from Matrix
 * @phpstan-import-type NumQuestion from NumericSeries
 * @phpstan-type TextQuestion array{
 *     kind: string, prompt: string, options: list<array{text: string}>, correct: int, explain: string
 * }
 */
final class Generator
{
    /**
     * Детерминированно по seed собирает тест; порядок — от простых заданий к сложным.
     *
     * @return list<QuestionData>
     */
    public static function build(int $seed): array
    {
        $rng = new Rng($seed);
        $items = [];
        foreach (Categories::BLUEPRINT as $cat => $difficulties) {
            foreach ($difficulties as $slot => $d) {
                $q = match ($cat) {
                    'pattern' => self::pattern($rng, $d, $slot),
                    'num' => NumericSeries::build($rng, $d),
                    default => self::text($rng, $d, $cat),
                };
                // kind — тип задания («num:3:fib»): единица, по которой калибруется сложность.
                $q = [...$q, 'kind' => "$cat:$d:{$q['kind']}", 'cat' => $cat, 'difficulty' => $d];
                $items[] = ['difficulty' => $d, 'order' => $rng->float(), 'q' => $q];
            }
        }
        // usort в PHP стабилен, как sort в Python.
        usort($items, static fn (array $a, array $b): int => [$a['difficulty'], $a['order']] <=> [$b['difficulty'], $b['order']]);

        $questions = [];
        foreach ($items as $n => $item) {
            $questions[] = $item['q'] + ['id' => 'q' . ($n + 1)];
        }

        return $questions;
    }

    /**
     * Вопросы для клиента: без ответов, сложности и пояснений.
     *
     * @param list<QuestionData> $questions
     * @return list<array<string, mixed>>
     */
    public static function publicQuestions(array $questions): array
    {
        $result = [];
        foreach ($questions as $q) {
            $pub = ['id' => $q['id'], 'prompt' => $q['prompt']];
            if (isset($q['series'])) {
                $pub['series'] = $q['series'];
            }
            if (isset($q['figure'])) {
                $pub['figure'] = $q['figure'];
            }
            $pub['options'] = $q['options'];
            $pub['category'] = Categories::title($q['cat']);
            $result[] = $pub;
        }

        return $result;
    }

    /**
     * В части слотов вместо матрицы — ряд со стрелкой: разнообразие форматов.
     *
     * @return FigQuestion
     */
    private static function pattern(Rng $rng, int $d, int $slot): array
    {
        return ($d === 2 && $slot === 4) || ($d === 4 && $slot === 9) ? Matrix::arrows($rng, $d) : Matrix::matrix($rng, $d);
    }

    /** @return TextQuestion */
    private static function text(Rng $rng, int $d, string $cat): array
    {
        $item = $cat === 'logic' ? Bank::logic($rng, $d) : Bank::verbal($rng, $d);

        return [
            'kind' => $item['kind'],
            'prompt' => $item['prompt'],
            'options' => array_map(static fn (string $o): array => ['text' => $o], $item['options']),
            'correct' => $item['correct'],
            'explain' => $item['explain'],
        ];
    }
}
