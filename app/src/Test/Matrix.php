<?php

declare(strict_types=1);

namespace Iq\Test;

/**
 * Визуальные задания: матрицы 3×3 и поворот стрелки (перенос _matrix, _arrows, _unique из app/generator.py).
 *
 * @phpstan-import-type Fig from Categories
 * @phpstan-import-type Figure from Categories
 * @phpstan-type FigQuestion array{
 *     kind: string, prompt: string, figure: Figure, options: list<array{fig: Fig}>,
 *     correct: int, explain: string
 * }
 */
final class Matrix
{
    public const array SHAPES = ['circle', 'square', 'triangle', 'diamond', 'cross'];
    public const array FILLS = ['none', 'light', 'solid'];
    /** Размер 1 — целое, как в Python, чтобы в JSON было 1, а не 1.0. */
    public const array SIZES = [0.5, 0.75, 1];
    public const array ATTR_NAME = [
        'shape' => 'форма', 'fill' => 'заливка', 'count' => 'количество фигур', 'size' => 'размер',
    ];
    public const array RULE_TEXT = [
        'row' => 'одинаково во всей строке и меняется от строки к строке',
        'col' => 'одинаково во всём столбце и меняется от столбца к столбцу',
        'latinA' => 'в каждой строке и в каждом столбце встречается по одному разу',
        'latinB' => 'в каждой строке и в каждом столбце встречается по одному разу',
        'sum' => 'в третьей клетке столько фигур, сколько в первых двух вместе',
        'sumCol' => 'в нижней клетке каждого столбца столько фигур, сколько в двух верхних вместе',
        'sub' => 'в третьей клетке строки столько фигур, на сколько в первой больше, чем во второй',
        'subCol' => 'в нижней клетке столбца столько фигур, на сколько в верхней больше, чем в средней',
    ];
    /**
     * Какие правила на каких признаках — по уровням сложности. На уровне 4 вместо col может выпасть row,
     * на уровне 5 счёт фигур идёт по одному из ARITHMETIC (сложение или вычитание, по строкам или столбцам).
     */
    public const array RULES = [
        1 => ['col', 'row'],
        2 => ['latinA', 'row'],
        3 => ['latinA', 'latinB'],
        4 => ['latinA', 'latinB', 'col'],
        5 => ['sum', 'latinA', 'latinB'],
    ];
    public const array ARITHMETIC = ['sum', 'sumCol', 'sub', 'subCol'];
    public const array SUM_ROWS = [[1, 1, 2], [1, 2, 3], [2, 1, 3], [1, 3, 4], [3, 1, 4], [2, 2, 4]];
    public const array SUB_ROWS = [[2, 1, 1], [3, 1, 2], [3, 2, 1], [4, 1, 3], [4, 2, 2], [4, 3, 1]];
    /** Сколько раз пробуем выпасть на ещё не встречавшийся в тесте набор правил. */
    private const int ATTEMPTS = 100;

    /**
     * Матрица и её набор правил («признак=правило» через «|»). Набор из $avoid не повторяется:
     * две матрицы с одинаковыми правилами в одном тесте выглядят как одно задание.
     *
     * @param list<string> $avoid
     * @return array{FigQuestion, string}
     */
    public static function matrix(Rng $rng, int $d, array $avoid = []): array
    {
        for ($try = 0; $try < self::ATTEMPTS; $try++) {
            [$attrs, $rules] = self::plan($rng, $d);
            $combo = self::combo($attrs, $rules);
            if (!in_array($combo, $avoid, true)) {
                return [self::build($rng, $attrs, $rules), $combo];
            }
        }
        throw new \LogicException("Не осталось новых наборов правил матрицы сложности $d");
    }

    /**
     * Какие признаки по каким правилам меняются.
     *
     * @return array{list<string>, list<string>}
     */
    private static function plan(Rng $rng, int $d): array
    {
        $rules = self::RULES[$d] ?? throw new \InvalidArgumentException("Нет матриц сложности $d");
        if ($rules[0] === 'sum') {
            // Арифметика работает только с количеством; форма и заливка — латинские квадраты.
            return [['count', ...$rng->sample(['shape', 'fill'], 2)], [$rng->choice(self::ARITHMETIC), ...array_slice($rules, 1)]];
        }
        if ($d === 4) {
            $rules[2] = $rng->choice(['col', 'row']);
        }
        // Количество и размер не меняем одновременно — фигуры стали бы нечитаемыми.
        $third = $rng->choice(['count', 'size']);

        return [$rng->sample(['shape', 'fill', $third], count($rules)), $rng->shuffle($rules)];
    }

    /**
     * Набор правил так, как его видит человек: два латинских квадрата неразличимы.
     *
     * @param list<string> $attrs
     * @param list<string> $rules
     */
    private static function combo(array $attrs, array $rules): string
    {
        $parts = [];
        foreach ($attrs as $i => $attr) {
            $parts[] = $attr . '=' . (str_starts_with($rules[$i], 'latin') ? 'latin' : $rules[$i]);
        }
        sort($parts);

        return implode('|', $parts);
    }

    /**
     * @param list<string> $attrs
     * @param list<string> $rules
     * @return FigQuestion
     */
    private static function build(Rng $rng, array $attrs, array $rules): array
    {
        /** @var array<string, list<int|float|string>> $values */
        $values = [
            'shape' => $rng->sample(self::SHAPES, 3),
            'fill' => $rng->sample(self::FILLS, 3),
            'count' => $rng->sample([1, 2, 3], 3),
            'size' => $rng->sample(self::SIZES, 3),
        ];
        $sums = $rng->sample(self::SUM_ROWS, 3);
        $subs = $rng->sample(self::SUB_ROWS, 3);
        $base = self::fig($rng->choice(self::SHAPES), 1, $rng->choice(['solid', 'light']), 0, 1);

        $cells = [];
        for ($r = 0; $r < 3; $r++) {
            for ($c = 0; $c < 3; $c++) {
                $fig = $base;
                foreach ($attrs as $i => $attr) {
                    $rule = $rules[$i];
                    $fig = self::setAttr($fig, $attr, match ($rule) {
                        'sum' => $sums[$r][$c],
                        'sumCol' => $sums[$c][$r],
                        'sub' => $subs[$r][$c],
                        'subCol' => $subs[$c][$r],
                        default => $values[$attr][self::index($rule, $r, $c)],
                    });
                }
                $cells[] = $fig;
            }
        }

        $answer = $cells[8];
        $wrong = [];
        foreach ($attrs as $attr) { // отвлекающие варианты отличаются от ответа одним-двумя признаками
            $pool = $attr === 'count' ? [1, 2, 3, 4] : match ($attr) {
                'shape' => self::SHAPES,
                'fill' => self::FILLS,
                default => self::SIZES,
            };
            foreach ($pool as $value) {
                if ($value != self::getAttr($answer, $attr)) {
                    $wrong[] = self::setAttr($answer, $attr, $value);
                }
            }
        }
        $wrong = $rng->shuffle($wrong);
        $first = $attrs[0];
        $extra = [];
        foreach ($wrong as $w) {
            foreach ($values[$first] as $v) {
                if (self::getAttr($w, $first) == self::getAttr($answer, $first)) {
                    $extra[] = self::setAttr($w, $first, $v);
                }
            }
        }
        $options = self::unique($rng, $answer, [...$wrong, ...$extra], 6);

        $parts = [];
        foreach ($attrs as $i => $attr) {
            $parts[] = self::ATTR_NAME[$attr] . ' — ' . self::RULE_TEXT[$rules[$i]];
        }

        return [
            'kind' => 'matrix',
            'prompt' => 'Какая фигура должна стоять на месте знака вопроса?',
            'figure' => ['cols' => 3, 'cells' => [...array_slice($cells, 0, 8), null]],
            'options' => array_map(static fn (array $o): array => ['fig' => $o], $options),
            'correct' => self::indexOfFig($options, $answer),
            'explain' => 'Правила: ' . implode('; ', $parts) . '.',
        ];
    }

    /** @return FigQuestion */
    public static function arrows(Rng $rng, int $d): array
    {
        $start = $rng->range(0, 8) * 45;
        if ($d <= 2) {
            $step = $rng->choice([45, 90, 135]);
            $steps = [$step, $step, $step, $step];
            $explain = "Стрелка каждый раз поворачивается на {$step}° по часовой стрелке.";
        } else {
            $first = $rng->choice([45, 90]);
            $steps = [];
            for ($i = 0; $i < 4; $i++) {
                $steps[] = $first + 45 * $i;
            }
            $explain = 'Угол поворота каждый раз увеличивается на 45°: '
                . implode(', ', array_map(static fn (int $s): string => "+{$s}°", $steps)) . '.';
        }
        $angles = [$start];
        foreach ($steps as $s) {
            $angles[] = ($angles[count($angles) - 1] + $s) % 360;
        }
        $answer = self::fig('arrow', 1, 'solid', $angles[4], 1);
        $wrong = array_map(
            static fn (int $a): array => self::fig('arrow', 1, 'solid', $a, 1),
            $rng->sample(range(0, 315, 45), 8),
        );
        $options = self::unique($rng, $answer, $wrong, 6);

        return [
            'kind' => 'arrows',
            'prompt' => 'Стрелка поворачивается по правилу. Какой будет следующая?',
            'figure' => [
                'cols' => 5,
                'cells' => [
                    ...array_map(static fn (int $a): array => self::fig('arrow', 1, 'solid', $a, 1), array_slice($angles, 0, 4)),
                    null,
                ],
            ],
            'options' => array_map(static fn (array $o): array => ['fig' => $o], $options),
            'correct' => self::indexOfFig($options, $answer),
            'explain' => $explain,
        ];
    }

    /**
     * Фигура. Ключи и порядок — как в Python (_fig); размер 1 остаётся целым.
     *
     * @param int|float $size
     * @return Fig
     */
    public static function fig(string $shape = 'circle', int $count = 1, string $fill = 'solid', int $rot = 0, int|float $size = 1): array
    {
        return ['shape' => $shape, 'count' => $count, 'fill' => $fill, 'rot' => $rot, 'size' => $size];
    }

    private static function index(string $rule, int $r, int $c): int
    {
        return match ($rule) {
            'row' => $r,
            'col' => $c,
            'latinA' => ($r + $c) % 3,
            'latinB' => (($r - $c) % 3 + 3) % 3, // как % в Python: результат неотрицательный
            default => throw new \LogicException("Нет правила $rule"),
        };
    }

    /**
     * @param Fig $fig
     */
    private static function getAttr(array $fig, string $attr): int|float|string
    {
        return match ($attr) {
            'shape' => $fig['shape'],
            'fill' => $fig['fill'],
            'count' => $fig['count'],
            'size' => $fig['size'],
            default => throw new \LogicException("Нет признака $attr"),
        };
    }

    /**
     * Копия фигуры с одним изменённым признаком.
     *
     * @param Fig $fig
     * @return Fig
     */
    private static function setAttr(array $fig, string $attr, int|float|string $value): array
    {
        switch ($attr) {
            case 'shape':
                if (is_string($value)) {
                    $fig['shape'] = $value;
                    return $fig;
                }
                break;
            case 'fill':
                if (is_string($value)) {
                    $fig['fill'] = $value;
                    return $fig;
                }
                break;
            case 'count':
                if (is_int($value)) {
                    $fig['count'] = $value;
                    return $fig;
                }
                break;
            case 'size':
                if (!is_string($value)) {
                    $fig['size'] = $value;
                    return $fig;
                }
                break;
        }
        throw new \LogicException("Недопустимое значение признака $attr");
    }

    /**
     * Первые n-1 различных неверных вариантов плюс ответ, в случайном порядке.
     *
     * @param Fig $answer
     * @param list<Fig> $wrong
     * @return list<Fig>
     */
    private static function unique(Rng $rng, array $answer, array $wrong, int $n): array
    {
        $picked = [];
        foreach ($wrong as $w) {
            // Сравнение == по значению, как у dict в Python (1 == 1.0, порядок ключей не важен).
            if ($w != $answer && !in_array($w, $picked, false)) {
                $picked[] = $w;
            }
        }
        if (count($picked) < $n - 1) {
            throw new \LogicException('мало отвлекающих вариантов');
        }

        return $rng->shuffle([...array_slice($picked, 0, $n - 1), $answer]);
    }

    /**
     * @param list<Fig> $options
     * @param Fig $answer
     */
    private static function indexOfFig(array $options, array $answer): int
    {
        foreach ($options as $i => $o) {
            if ($o == $answer) {
                return $i;
            }
        }
        throw new \LogicException('ответа нет среди вариантов');
    }
}
