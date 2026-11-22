<?php

declare(strict_types=1);

namespace Iq\Scoring;

use Iq\Test\Categories;

/**
 * Оценка результата по стандартной шкале IQ (среднее 100, σ = 15).
 *
 * Уровень способности θ — апостериорное среднее в трёхпараметрической модели IRT при нормальном
 * априорном распределении; IQ = 100 + 15·θ, разброс оценки даёт погрешность. Порт app/scoring.py.
 *
 * @phpstan-import-type QuestionData from Categories
 * @phpstan-type Breakdown array<string, array{correct: int, total: int}>
 * @phpstan-type Level array{title: string, text: string}
 * @phpstan-type Result array{iq: int, margin: int, percentile: int, breakdown: Breakdown, correct: int, total: int}
 * @phpstan-type ReviewItem array{
 *     n: int, category: string, difficulty: int, prompt: string, series: string|null, figure: mixed,
 *     your: mixed, right: mixed, is_correct: bool, explain: string
 * }
 */
final class Scorer
{
    /** Порядок важен: берётся первый подходящий порог. */
    private const array LEVELS = [
        [130, 'Очень высокий', 'Вы справились почти со всеми заданиями, включая самые сложные. '
            . 'Такой результат показывает около 2% людей.'],
        [120, 'Высокий', 'Вы уверенно решаете задачи повышенной сложности и быстро находите закономерности.'],
        [110, 'Выше среднего', 'Вы решаете большинство задач и ошибаетесь в основном на сложных.'],
        [90, 'Средний', 'Результат в диапазоне, в который попадает примерно половина людей.'],
        [0, 'Ниже среднего', 'Часть заданий далась тяжело. На результат сильно влияют усталость, спешка и '
            . 'непривычный формат — стоит попробовать ещё раз в спокойной обстановке.'],
    ];

    private const array STRENGTH = [
        'num' => 'Вы хорошо видите числовые закономерности — это основа аналитических и количественных задач.',
        'verbal' => 'Вы точно улавливаете связи между понятиями — это помогает быстро разбираться в новой информации.',
        'logic' => 'Вы аккуратно делаете выводы из условий и не поддаётесь на интуитивно «очевидные» ответы.',
        'pattern' => 'Вы легко замечаете визуальные правила и удерживаете в голове несколько признаков сразу.',
    ];

    private const array GROWTH = [
        'num' => 'Числовые ряды: полезно выписывать разницу между соседними числами — правило часто спрятано в ней.',
        'verbal' => 'Аналогии: сформулируйте связь первой пары одной фразой и подставьте её ко второй паре.',
        'logic' => 'Логические выводы: проверяйте, следует ли ответ из условий, а не просто звучит правдоподобно.',
        'pattern' => 'Визуальные паттерны: разбирайте признаки по отдельности — форма, количество, заливка, размер.',
    ];

    /**
     * @param QuestionData $question
     * @param array<array-key, mixed> $answers
     */
    public static function isCorrect(array $question, array $answers): bool
    {
        return ($answers[$question['id']] ?? null) === $question['correct'];
    }

    /**
     * Откалиброванная сложность типа задания, а пока данных нет — экспертная по уровню.
     *
     * @param QuestionData $question
     * @param array<string, int|float>|null $calibrated
     */
    public static function difficultyOf(array $question, ?array $calibrated): float
    {
        return (float)($calibrated[$question['kind']] ?? Model::DIFFICULTY[$question['difficulty']]);
    }

    /**
     * Апостериорные среднее и стандартное отклонение θ. Пропущенный ответ считается неверным.
     *
     * @param list<QuestionData> $questions
     * @param array<array-key, mixed> $answers
     * @param array<string, int|float>|null $calibrated
     * @return array{float, float}
     */
    public static function estimate(array $questions, array $answers, ?array $calibrated = null): array
    {
        $grid = Model::grid();
        $posterior = [];
        foreach ($grid as $t) {
            $posterior[] = exp(-$t * $t / 2);
        }
        $n = count($grid);
        // Один проход по сетке на вопрос; порядок умножений тот же, что в Python (важно для точности).
        foreach ($questions as $q) {
            $guess = 1 / count($q['options']);
            $b = self::difficultyOf($q, $calibrated);
            $ok = self::isCorrect($q, $answers);
            $scale = 1 - $guess;
            for ($i = 0; $i < $n; $i++) {
                $p = $guess + $scale / (1 + exp(-Model::DISCRIMINATION * ($grid[$i] - $b)));
                $posterior[$i] *= $ok ? $p : 1 - $p;
            }
        }
        $total = array_sum($posterior);
        $sum = 0.0;
        foreach ($grid as $i => $t) {
            $sum += $t * $posterior[$i];
        }
        $mean = $sum / $total;
        $varSum = 0.0;
        foreach ($grid as $i => $t) {
            $varSum += ($t - $mean) ** 2 * $posterior[$i];
        }
        return [$mean, sqrt($varSum / $total)];
    }

    /**
     * Функция ошибок. В PHP её нет, поэтому — ряд erf(x) = 2/√π · e^(−x²) · Σ 2ⁿx^(2n+1)/(2n+1)!!.
     * Все члены положительны, потеря точности от вычитания исключена (~1e-16 при |x| < 6).
     */
    public static function erf(float $x): float
    {
        $ax = abs($x);
        if ($ax >= 6.0) {
            return $x < 0 ? -1.0 : 1.0;
        }
        $term = $ax;
        $sum = $ax;
        for ($n = 1; $n < 500 && $term > 1e-17 * $sum; $n++) {
            $term *= 2 * $ax * $ax / (2 * $n + 1);
            $sum += $term;
        }
        $value = 2 / sqrt(M_PI) * exp(-$ax * $ax) * $sum;
        return $x < 0 ? -$value : $value;
    }

    /** Доля людей с результатом ниже (в процентах, 1–99). */
    public static function percentileOf(int $iq): int
    {
        $cdf = 0.5 * (1 + self::erf(($iq - 100) / (15 * sqrt(2))));
        return min(99, max(1, self::pyRound($cdf * 100)));
    }

    /**
     * @param list<QuestionData> $questions
     * @param array<array-key, mixed> $answers
     * @param array<string, int|float>|null $calibrated
     * @return Result
     */
    public static function score(array $questions, array $answers, ?array $calibrated = null): array
    {
        [$theta, $spread] = self::estimate($questions, $answers, $calibrated);
        $iq = self::pyRound(100 + 15 * $theta);
        $totals = $rights = array_fill_keys(array_keys(Categories::TITLES), 0);
        $correct = 0;
        foreach ($questions as $q) {
            $totals[$q['cat']]++;
            if (self::isCorrect($q, $answers)) {
                $rights[$q['cat']]++;
                $correct++;
            }
        }
        $breakdown = [];
        foreach ($totals as $key => $total) {
            $breakdown[$key] = ['correct' => $rights[$key], 'total' => $total];
        }
        return [
            'iq' => $iq,
            'margin' => self::pyRound(15 * $spread),
            'percentile' => self::percentileOf($iq),
            'breakdown' => $breakdown,
            'correct' => $correct,
            'total' => count($questions),
        ];
    }

    /** @return Level */
    public static function levelFor(int $iq): array
    {
        foreach (self::LEVELS as [$threshold, $title, $text]) {
            if ($iq >= $threshold) {
                return ['title' => $title, 'text' => $text];
            }
        }
        throw new \LogicException('unreachable');
    }

    /**
     * Короткие выводы для отчёта. При равенстве долей берётся первая категория в порядке разбивки —
     * как у max()/min() над словарём в Python.
     *
     * @param Breakdown $breakdown
     * @return list<string>
     */
    public static function insights(array $breakdown, int $durationSec, int $total): array
    {
        $ratio = [];
        foreach ($breakdown as $key => $v) {
            $ratio[$key] = $v['correct'] / $v['total'];
        }
        $best = $worst = null;
        foreach ($ratio as $key => $r) {
            if ($best === null || $r > $ratio[$best]) {
                $best = $key;
            }
            if ($worst === null || $r < $ratio[$worst]) {
                $worst = $key;
            }
        }
        if ($best === null || $worst === null) {
            throw new \InvalidArgumentException('Пустая разбивка по категориям');
        }
        $out = [];
        if ($ratio[$best] > 0) {
            $out[] = self::STRENGTH[$best];
        }
        if ($ratio[$worst] < 1 && $worst !== $best) {
            $out[] = self::GROWTH[$worst];
        }
        $perQuestion = $durationSec / $total;
        if ($perQuestion < 10) {
            $out[] = 'Вы отвечали очень быстро — в среднем меньше 10 секунд на вопрос. '
                . 'Если дать себе больше времени на сложные задания, результат обычно растёт.';
        } elseif ($perQuestion > 60) {
            $out[] = 'Вы не торопились и обдумывали ответы — это снижает число случайных ошибок.';
        } else {
            $out[] = 'Темп прохождения ровный: вы не спешили и не застревали на отдельных вопросах.';
        }
        return $out;
    }

    /**
     * Разбор ответов для платного отчёта.
     *
     * @param list<QuestionData> $questions
     * @param array<array-key, mixed> $answers
     * @return list<ReviewItem>
     */
    public static function review(array $questions, array $answers): array
    {
        $out = [];
        foreach ($questions as $i => $q) {
            $chosen = $answers[$q['id']] ?? null;
            $out[] = [
                'n' => $i + 1,
                'category' => Categories::title($q['cat']),
                'difficulty' => $q['difficulty'],
                'prompt' => $q['prompt'],
                'series' => $q['series'] ?? null,
                'figure' => $q['figure'] ?? null,
                'your' => is_int($chosen) ? $q['options'][$chosen] : null,
                'right' => $q['options'][$q['correct']],
                'is_correct' => $chosen === $q['correct'],
                'explain' => $q['explain'],
            ];
        }
        return $out;
    }

    /** round() из Python — «банковское» (половины к чётному), у PHP по умолчанию от нуля. */
    private static function pyRound(float $value): int
    {
        return (int)round($value, 0, PHP_ROUND_HALF_EVEN);
    }
}
