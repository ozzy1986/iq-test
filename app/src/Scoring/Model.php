<?php

declare(strict_types=1);

namespace Iq\Scoring;

/**
 * Параметры модели IRT (3PL) — общие для подсчёта результата и калибровки.
 * Значения совпадают с Python-версией (app/scoring.py).
 */
final class Model
{
    public const float DISCRIMINATION = 1.3;

    /** Экспертная сложность по уровню 1–5, в единицах стандартного отклонения. */
    public const array DIFFICULTY = [1 => -2.0, 2 => -1.0, 3 => 0.0, 4 => 1.0, 5 => 2.0];

    /**
     * Сетка значений θ: от −4 до 4 с шагом 0.05 (161 точка), как GRID в Python.
     *
     * @return list<float>
     */
    public static function grid(): array
    {
        return self::$grid ??= array_map(static fn (int $i): float => -4 + 0.05 * $i, range(0, 160));
    }

    /** @var list<float>|null */
    private static ?array $grid = null;

    /** Вероятность верного ответа при уровне θ, сложности b и шансе угадать $guess. */
    public static function probability(float $theta, float $b, float $guess): float
    {
        return $guess + (1 - $guess) / (1 + exp(-self::DISCRIMINATION * ($theta - $b)));
    }
}
