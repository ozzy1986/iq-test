<?php

declare(strict_types=1);

namespace Iq\Test;

/**
 * Числовые ряды (перенос _num_rule и _numeric из app/generator.py).
 *
 * @phpstan-type NumQuestion array{
 *     kind: string, prompt: string, series: string, options: list<array{text: string}>,
 *     correct: int, explain: string
 * }
 */
final class NumericSeries
{
    /**
     * Типы рядов по уровням сложности. Имя типа попадает в данные задания — по нему идёт калибровка,
     * поэтому существующие имена не меняются, новые добавляются в конец списка уровня.
     */
    public const array KINDS = [
        1 => ['arith', 'geom'],
        2 => ['alt', 'grow', 'sq'],
        3 => ['dbl', 'fib', 'mix', 'pron'],
        4 => ['rec', 'second', 'triple', 'cube', 'inter'],
        5 => ['ops', 'fact', 'trib', 'sqd', 'primes', 'recinc', 'mix2'],
    ];

    private const array PRIMES = [2, 3, 5, 7, 11, 13, 17, 19, 23];

    /**
     * Ряд заданной сложности по правилу, которого ещё нет в $avoid (повтор правила в тесте — повтор задания).
     *
     * @param list<string> $avoid
     * @return NumQuestion
     */
    public static function build(Rng $rng, int $d, array $avoid = []): array
    {
        $kinds = array_values(array_diff(self::KINDS[$d] ?? throw new \InvalidArgumentException("Нет рядов сложности $d"), $avoid));
        if ($kinds === []) {
            throw new \LogicException("Не осталось новых правил рядов сложности $d");
        }
        $kind = $rng->choice($kinds);
        [$seq, $explain] = self::rule($rng, $d, $kind);
        $n = count($seq);
        $answer = $seq[$n - 1];
        $lastStep = $answer - $seq[$n - 2];
        // Python: `answer + last_step // 2 or answer + 3` — при нулевом результате берётся запасной вариант.
        // Сдвиг вправо на 1 — это floor-деление на 2, как // в Python (и для отрицательных).
        $half = $answer + ($lastStep >> 1);
        $wrong = [
            $answer + 1, $answer - 1, $answer + 2, $seq[$n - 2] + ($seq[$n - 2] - $seq[$n - 3]), $answer - 2,
            $half !== 0 ? $half : $answer + 3, $answer + 10, $answer - 10, $answer + 5,
        ];
        [$options, $right] = Bank::numericOptions($rng, $answer, $wrong);

        return [
            'kind' => $kind,
            'prompt' => 'Какое число продолжает ряд?',
            'series' => implode(', ', array_slice($seq, 0, -1)) . ', ?',
            'options' => array_map(static fn (string $o): array => ['text' => $o], $options),
            'correct' => $right,
            'explain' => "$explain Ответ: $answer.",
        ];
    }

    /**
     * Ряд заданного типа (последний элемент — ответ) и пояснение.
     *
     * @return array{list<int>, string}
     */
    private static function rule(Rng $rng, int $d, string $kind): array
    {
        return match ($d) {
            1 => self::level1($rng, $kind),
            2 => self::level2($rng, $kind),
            3 => self::level3($rng, $kind),
            4 => self::level4($rng, $kind),
            default => self::level5($rng, $kind),
        };
    }

    /** @return array{list<int>, string} */
    private static function level1(Rng $rng, string $kind): array
    {
        if ($kind === 'arith') {
            $a = $rng->int(1, 9);
            $k = $rng->int(2, 9);
            $seq = [];
            for ($i = 0; $i < 6; $i++) {
                $seq[] = $a + $k * $i;
            }
            return [$seq, "Каждое число больше предыдущего на $k."];
        }
        $a = $rng->int(1, 4);
        $q = $rng->choice([2, 3]);
        $seq = [];
        for ($i = 0; $i < 5; $i++) {
            $seq[] = $a * $q ** $i;
        }
        return [$seq, "Каждое число в $q раза больше предыдущего."];
    }

    /** @return array{list<int>, string} */
    private static function level2(Rng $rng, string $kind): array
    {
        if ($kind === 'alt') {
            $a = $rng->int(5, 15);
            $up = $rng->int(3, 6);
            $down = $rng->int(1, 2);
            $seq = [$a];
            for ($i = 0; $i < 6; $i++) {
                $seq[] = self::last($seq) + ($i % 2 === 0 ? $up : -$down);
            }
            return [$seq, "Шаги чередуются: +{$up}, −{$down}, +{$up}, −{$down}…"];
        }
        if ($kind === 'grow') {
            $a = $rng->int(1, 6);
            $k = $rng->int(1, 3);
            $seq = [$a];
            for ($i = 0; $i < 5; $i++) {
                $seq[] = self::last($seq) + $k + $i;
            }
            return [$seq, "Прибавка каждый раз растёт на 1: +{$k}, +" . ($k + 1) . ', +' . ($k + 2) . '…'];
        }
        $n = $rng->int(1, 4);
        $seq = [];
        for ($i = 0; $i < 6; $i++) {
            $seq[] = ($n + $i) ** 2;
        }
        return [$seq, "Это квадраты чисел подряд: {$n}², " . ($n + 1) . '², ' . ($n + 2) . '²…'];
    }

    /** @return array{list<int>, string} */
    private static function level3(Rng $rng, string $kind): array
    {
        if ($kind === 'dbl') {
            $a = $rng->int(1, 5);
            $k = $rng->int(1, 3);
            $seq = [$a];
            for ($i = 0; $i < 5; $i++) {
                $seq[] = self::last($seq) + $k * 2 ** $i;
            }
            return [$seq, "Прибавка каждый раз удваивается: +{$k}, +" . (2 * $k) . ', +' . (4 * $k) . ', +' . (8 * $k) . '…'];
        }
        if ($kind === 'fib') {
            $seq = [$rng->int(1, 4), $rng->int(2, 5)];
            for ($i = 0; $i < 5; $i++) {
                $n = count($seq);
                $seq[] = $seq[$n - 1] + $seq[$n - 2];
            }
            return [$seq, 'Каждое число равно сумме двух предыдущих.'];
        }
        if ($kind === 'pron') {
            $n = $rng->int(1, 5);
            $seq = [];
            for ($i = 0; $i < 6; $i++) {
                $seq[] = ($n + $i) * ($n + $i + 1);
            }
            return [$seq, "Это произведения соседних чисел: {$n}×" . ($n + 1) . ', ' . ($n + 1) . '×' . ($n + 2) . ', '
                . ($n + 2) . '×' . ($n + 3) . '…'];
        }
        $a = $rng->int(1, 5);
        $b = $rng->int(10, 20);
        $p = $rng->int(2, 4);
        $q = $rng->int(5, 7);
        $seq = [];
        for ($i = 0; $i < 9; $i++) {
            $seq[] = $i % 2 === 0 ? $a + $p * intdiv($i, 2) : $b + $q * intdiv($i, 2);
        }
        return [$seq, "Чередуются два ряда: числа на нечётных местах растут на $p, на чётных — на $q. "
            . 'Следующее число — из первого ряда.'];
    }

    /** @return array{list<int>, string} */
    private static function level4(Rng $rng, string $kind): array
    {
        if ($kind === 'rec') {
            $a = $rng->int(1, 4);
            $c = $rng->choice([1, 3, -1]);
            if ($c === -1) {
                $a = max($a, 2);
            }
            $seq = [$a];
            for ($i = 0; $i < 5; $i++) {
                $seq[] = self::last($seq) * 2 + $c;
            }
            return [$seq, 'Каждое число — это предыдущее, умноженное на 2, ' . ($c > 0 ? 'плюс' : 'минус') . ' ' . abs($c) . '.'];
        }
        if ($kind === 'second') {
            $a = $rng->int(1, 5);
            $first = $rng->int(2, 5);
            $step = $rng->int(2, 4);
            $seq = [$a];
            for ($i = 0; $i < 5; $i++) {
                $seq[] = self::last($seq) + $first + $step * $i;
            }
            return [$seq, "Прибавка растёт на {$step}: +{$first}, +" . ($first + $step) . ', +' . ($first + 2 * $step) . '…'];
        }
        if ($kind === 'cube') {
            $n = $rng->int(1, 3);
            $seq = [];
            for ($i = 0; $i < 5; $i++) {
                $seq[] = ($n + $i) ** 3;
            }
            return [$seq, "Это кубы чисел подряд: {$n}³, " . ($n + 1) . '³, ' . ($n + 2) . '³…'];
        }
        if ($kind === 'inter') {
            $a = $rng->int(1, 4);
            $b = $rng->int(5, 15);
            $k = $rng->int(3, 9);
            $seq = [];
            for ($i = 0; $i < 9; $i++) {
                $seq[] = $i % 2 === 0 ? $a * 2 ** intdiv($i, 2) : $b + $k * intdiv($i, 2);
            }
            return [$seq, 'Чередуются два ряда: числа на нечётных местах каждый раз удваиваются, '
                . "на чётных — растут на $k. Следующее число — из первого ряда."];
        }
        $a = $rng->int(2, 3);
        $k = $rng->int(1, 2);
        $seq = [$a];
        for ($i = 0; $i < 4; $i++) {
            $seq[] = self::last($seq) * 3 - $k;
        }
        return [$seq, "Каждое число — это предыдущее, умноженное на 3, минус $k."];
    }

    /** @return array{list<int>, string} */
    private static function level5(Rng $rng, string $kind): array
    {
        if ($kind === 'ops') {
            $a = $rng->int(1, 3);
            $k = $rng->int(2, 4);
            $seq = [$a];
            for ($i = 0; $i < 6; $i++) {
                $seq[] = $i % 2 === 0 ? self::last($seq) * 2 : self::last($seq) + $k;
            }
            return [$seq, "Действия чередуются: ×2, +{$k}, ×2, +{$k}…"];
        }
        if ($kind === 'fact') {
            $seq = [$rng->int(1, 3)];
            for ($i = 2; $i < 7; $i++) {
                $seq[] = self::last($seq) * $i;
            }
            return [$seq, 'Множитель каждый раз растёт на 1: ×2, ×3, ×4, ×5, ×6.'];
        }
        if ($kind === 'trib') {
            $seq = $rng->choice([[1, 1, 2], [1, 2, 3], [2, 2, 3], [1, 3, 4]]);
            for ($i = 0; $i < 4; $i++) {
                $n = count($seq);
                $seq[] = $seq[$n - 1] + $seq[$n - 2] + $seq[$n - 3];
            }
            return [$seq, 'Каждое число равно сумме трёх предыдущих.'];
        }
        if ($kind === 'sqd') {
            $a = $rng->int(1, 6);
            $seq = [$a];
            for ($i = 1; $i < 6; $i++) {
                $seq[] = self::last($seq) + $i * $i;
            }
            return [$seq, 'Прибавляются квадраты подряд: +1, +4, +9, +16, +25.'];
        }
        if ($kind === 'primes') {
            $from = $rng->int(0, 2);
            $steps = array_slice(self::PRIMES, $from, 6);
            $seq = [$rng->int(1, 10)];
            foreach ($steps as $p) {
                $seq[] = self::last($seq) + $p;
            }
            return [$seq, 'Прибавляются простые числа по порядку: +' . implode(', +', $steps) . '.'];
        }
        if ($kind === 'recinc') {
            $seq = [$rng->int(1, 4)];
            for ($i = 1; $i < 6; $i++) {
                $seq[] = self::last($seq) * 2 + $i;
            }
            return [$seq, 'Каждое число — удвоенное предыдущее плюс номер шага: ×2+1, ×2+2, ×2+3, ×2+4, ×2+5.'];
        }
        // mix2: квадраты на нечётных местах и убывающая арифметическая прогрессия на чётных.
        $m = $rng->int(2, 4);
        $b = $rng->int(30, 45);
        $k = $rng->int(2, 5);
        $seq = [];
        for ($i = 0; $i < 9; $i++) {
            $seq[] = $i % 2 === 0 ? ($m + intdiv($i, 2)) ** 2 : $b - $k * intdiv($i, 2);
        }
        return [$seq, "Чередуются два ряда: на нечётных местах — квадраты чисел подряд ({$m}², " . ($m + 1) . '², '
            . ($m + 2) . "²…), на чётных — числа, убывающие на $k. Следующее число — из первого ряда."];
    }

    /** @param list<int> $seq */
    private static function last(array $seq): int
    {
        return $seq[count($seq) - 1];
    }
}
