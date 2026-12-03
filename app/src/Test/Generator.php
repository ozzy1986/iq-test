<?php

declare(strict_types=1);

namespace Iq\Test;

/**
 * Сборка теста: 30 заданий нарастающей сложности, новые при каждом прохождении (перенос app/generator.py).
 * Сами задания делает QuestionFactory; здесь — состав по схеме Categories::BLUEPRINT, порядок и номера.
 * Правильные ответы и пояснения хранятся вместе с прохождением на сервере и клиенту не отдаются.
 *
 * @phpstan-import-type QuestionData from Categories
 */
final class Generator
{
    /** Позиции в схеме визуальных заданий (Categories::BLUEPRINT['pattern']), где стоит стрелка: уровни 2 и 4. */
    private const array ARROW_SLOTS = [4, 8];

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
            // Уже выданные в категории типы: второй ряд по тому же правилу или та же матрица
            // воспринимаются как повтор задания, поэтому каждый следующий выбирается из оставшихся.
            $used = [];
            foreach ($difficulties as $slot => $d) {
                $arrow = $cat === 'pattern' && in_array($slot, self::ARROW_SLOTS, true);
                [$q, $used[]] = QuestionFactory::one($rng, $cat, $d, $used, $arrow);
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
        return array_map(QuestionFactory::public(...), $questions);
    }
}
