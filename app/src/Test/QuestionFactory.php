<?php

declare(strict_types=1);

namespace Iq\Test;

/**
 * Одно задание категории и уровня — общая точка для IQ-теста (Generator), задачи дня, тренировок и дуэлей
 * (docs/PLAN-SUBSCRIPTION.md, §5.5). Числовые ряды и матрицы строятся по правилам, вербальные и логические — из банка.
 *
 * Порядок обращений к Rng — тот же, что был у Generator до выноса фабрики: по seed из токена первого задания тест
 * пересобирается, и у человека с открытой главной не должен смениться тест (GeneratorGoldenTest).
 *
 * @phpstan-import-type QuestionData from Categories
 * @phpstan-import-type Option from Categories
 * @phpstan-import-type Figure from Categories
 * @phpstan-type TextQuestion array{
 *     kind: string, prompt: string, options: list<array{text: string}>, correct: int, explain: string
 * }
 * @phpstan-type Draft array{
 *     kind: string, cat: string, difficulty: int, prompt: string,
 *     series?: string, figure?: Figure, options: list<Option>, correct: int, explain: string
 * }
 */
final class QuestionFactory
{
    /**
     * Задание без id (его ставит тот, кто собирает набор) и его тип для списка повторов.
     * kind в задании — «категория:уровень:тип» («num:3:fib»): единица, по которой калибруется сложность.
     *
     * @param list<string> $avoid типы, которые уже были (в этом тесте или недавно у человека)
     * @param bool $arrow вместо матрицы — ряд со стрелкой (только pattern)
     * @return array{Draft, string}
     * @throws \LogicException тип для замены не нашёлся — все варианты уровня уже в $avoid
     */
    public static function one(Rng $rng, string $cat, int $difficulty, array $avoid = [], bool $arrow = false): array
    {
        [$q, $type] = match ($cat) {
            'pattern' => $arrow ? [Matrix::arrows($rng, $difficulty), "arrows:$difficulty"] : Matrix::matrix($rng, $difficulty, $avoid),
            'num' => self::typed(NumericSeries::build($rng, $difficulty, $avoid)),
            'logic', 'verbal' => self::typed(self::text($rng, $difficulty, $cat, $avoid)),
            default => throw new \InvalidArgumentException("Нет категории $cat"),
        };
        return [[...$q, 'kind' => "$cat:$difficulty:{$q['kind']}", 'cat' => $cat, 'difficulty' => $difficulty], $type];
    }

    /**
     * Задание для клиента: без верного ответа, пояснения, типа и сложности.
     *
     * @param QuestionData $question
     * @return array<string, mixed>
     */
    public static function public(array $question): array
    {
        $pub = ['id' => $question['id'], 'prompt' => $question['prompt']];
        if (isset($question['series'])) {
            $pub['series'] = $question['series'];
        }
        if (isset($question['figure'])) {
            $pub['figure'] = $question['figure'];
        }
        $pub['options'] = $question['options'];
        $pub['category'] = Categories::title($question['cat']);
        return $pub;
    }

    /**
     * Задание и его тип для проверки повторов (у рядов и текстовых заданий тип — это kind).
     *
     * @template Q of array{kind: string}
     * @param Q $q
     * @return array{Q, string}
     */
    private static function typed(array $q): array
    {
        return [$q, $q['kind']];
    }

    /**
     * @param list<string> $avoid
     * @return TextQuestion
     */
    private static function text(Rng $rng, int $d, string $cat, array $avoid): array
    {
        $item = $cat === 'logic' ? Bank::logic($rng, $d, $avoid) : Bank::verbal($rng, $d, $avoid);

        return [
            'kind' => $item['kind'],
            'prompt' => $item['prompt'],
            'options' => array_map(static fn (string $o): array => ['text' => $o], $item['options']),
            'correct' => $item['correct'],
            'explain' => $item['explain'],
        ];
    }
}
