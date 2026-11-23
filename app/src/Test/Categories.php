<?php

declare(strict_types=1);

namespace Iq\Test;

/**
 * Категории заданий и форма данных задания — общие для генератора, подсчёта и API.
 *
 * Задание хранится в JSON прохождения как массив (как в Python-версии):
 *
 * @phpstan-type Fig array{shape: string, count: int, fill: string, rot: int, size: int|float}
 * @phpstan-type Option array{text: string}|array{fig: Fig}
 * @phpstan-type Figure array{cols: int, cells: list<Fig|null>}
 * @phpstan-type QuestionData array{
 *     id: string, kind: string, cat: string, difficulty: int, prompt: string,
 *     series?: string, figure?: Figure, options: list<Option>, correct: int, explain: string
 * }
 */
final class Categories
{
    /** Порядок важен: так категории идут в разбивке результата. */
    public const array TITLES = [
        'pattern' => 'Визуальные паттерны',
        'num' => 'Числовые закономерности',
        'logic' => 'Логические выводы',
        'verbal' => 'Вербальная логика',
    ];

    /**
     * Сколько заданий каждой сложности (1–5) даёт категория. Всего 30: по уровням 7, 8, 4, 4, 7.
     * Общий уровень (сумма сложностей 86) — как у первой схемы, которую владелец счёл нормальной,
     * но самых трудных заданий 7 вместо 5: за счёт заданий уровня 4 и более лёгкой середины.
     */
    public const array BLUEPRINT = [
        'pattern' => [1, 1, 1, 2, 2, 2, 2, 3, 4, 5, 5, 5],
        'num' => [1, 1, 2, 2, 3, 4, 5, 5],
        'logic' => [1, 2, 3, 4, 5],
        'verbal' => [1, 2, 3, 4, 5],
    ];

    public const int TOTAL = 30;
    public const int MINUTES = 15;

    public static function title(string $key): string
    {
        return self::TITLES[$key] ?? throw new \InvalidArgumentException("Нет категории $key");
    }
}
