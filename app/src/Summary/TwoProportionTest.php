<?php

declare(strict_types=1);

namespace Iq\Summary;

/**
 * Двусторонний z-тест для двух долей с общей оценкой доли (pooled) и словесный вывод для владельца.
 * Допущения, о которых вывод предупреждает: выборки независимы, размер выборки заранее выбран (нельзя
 * останавливать тест при первом «значимом» p), конверсия не меняется по дням недели.
 */
final class TwoProportionTest
{
    /** Меньше посетителей в любом варианте — вывода не делаем. */
    public const int MIN_VISITORS = 100;
    /** Меньше событий (успехов) на оба варианта вместе — доли слишком шаткие. */
    public const int MIN_SUCCESSES = 10;
    public const float ALPHA = 0.05;

    /**
     * @return float|null p-value; null — тест не определён (пустая выборка или доля 0 / 100 % в обоих вариантах)
     */
    public static function pValue(int $x1, int $n1, int $x2, int $n2): ?float
    {
        if ($n1 <= 0 || $n2 <= 0) {
            return null;
        }
        $pooled = ($x1 + $x2) / ($n1 + $n2);
        $variance = $pooled * (1 - $pooled) * (1 / $n1 + 1 / $n2);
        if ($variance <= 0.0) {
            return null;
        }
        $z = ($x1 / $n1 - $x2 / $n2) / sqrt($variance);
        return min(1.0, self::erfc(abs($z) / M_SQRT2));
    }

    /**
     * Вывод для варианта (x1 из n1) против контроля (x2 из n2).
     *
     * @return array{code: string, text: string}
     */
    public static function verdict(int $x1, int $n1, int $x2, int $n2): array
    {
        if (min($n1, $n2) < self::MIN_VISITORS) {
            return ['code' => 'low_data', 'text' => 'Данных мало: нужно хотя бы ' . self::MIN_VISITORS . ' посетителей в каждом варианте'];
        }
        if ($x1 + $x2 < self::MIN_SUCCESSES) {
            return ['code' => 'low_data', 'text' => 'Данных мало: событий меньше ' . self::MIN_SUCCESSES . ' на оба варианта'];
        }
        $p = self::pValue($x1, $n1, $x2, $n2);
        if ($p === null) {
            return ['code' => 'low_data', 'text' => 'Данных мало: доли не различить'];
        }
        $shown = number_format($p, $p < 0.001 ? 4 : 3, '.', '');
        if ($p < self::ALPHA) {
            $better = $x1 / $n1 > $x2 / $n2;
            return [
                'code' => $better ? 'better' : 'worse',
                'text' => ($better ? 'Лучше контроля' : 'Хуже контроля') . " (p = $shown). Различие вряд ли случайно; не останавливайте тест по первому же p < 0,05 — набирайте запланированную выборку",
            ];
        }
        return ['code' => 'no_difference', 'text' => "Различия не видно (p = $shown). Это не значит, что их нет: возможно, данных ещё мало"];
    }

    /** Дополнительная функция ошибок, относительная погрешность < 1,2·10⁻⁷ (Numerical Recipes, erfcc). */
    private static function erfc(float $x): float
    {
        $z = abs($x);
        $t = 1.0 / (1.0 + 0.5 * $z);
        $poly = -$z * $z - 1.26551223 + $t * (1.00002368 + $t * (0.37409196 + $t * (0.09678418 + $t * (-0.18628806
            + $t * (0.27886807 + $t * (-1.13520398 + $t * (1.48851587 + $t * (-0.82215223 + $t * 0.17087277))))))));
        $answer = $t * exp($poly);
        return $x >= 0 ? $answer : 2.0 - $answer;
    }
}
