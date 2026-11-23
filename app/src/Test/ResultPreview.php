<?php

declare(strict_types=1);

namespace Iq\Test;

use Iq\Scoring\Scorer;

/**
 * Бесплатная часть результата для paywall (Preview из docs/api.md).
 *
 * Отдаётся без подписки, поэтому собирается белым списком: IQ с погрешностью, перцентиль, уровень
 * и одна самая сильная категория. Остальная разбивка, выводы, разбор и история — только в платном /result.
 * Числа берутся из сохранённого при завершении результата, чтобы превью совпадало с отчётом
 * и не менялось после перекалибровки сложностей.
 *
 * @phpstan-import-type Level from Scorer
 * @phpstan-type Teaser array{key: string, title: string, correct: int, total: int}
 * @phpstan-type Preview array{
 *     duration_sec: int, answered: int, total: int, categories: list<string>,
 *     iq: int, margin: int, percentile: int, level: Level, teaser: Teaser
 * }
 */
final class ResultPreview
{
    /** @return Preview */
    public static function of(TestSession $s): array
    {
        $iq = $s->iq;
        $margin = $s->iqMargin;
        $percentile = $s->percentile;
        if (!$s->isFinished() || $iq === null || $margin === null || $percentile === null || $s->breakdown === null) {
            throw new \LogicException('Превью есть только у завершённого прохождения с результатом');
        }
        return [
            'duration_sec' => $s->durationSec(),
            'answered' => count($s->answers),
            'total' => count($s->questions),
            'categories' => array_values(Categories::TITLES),
            'iq' => $iq,
            'margin' => $margin,
            'percentile' => $percentile,
            'level' => Scorer::levelFor($iq),
            'teaser' => self::teaser($s->breakdown),
        ];
    }

    /**
     * Самая сильная категория по доле верных; при равенстве — раньше по порядку категорий.
     * Доли сравниваются перекрёстным умножением: целые без погрешностей деления.
     *
     * @param array<string, array{correct: int, total: int}> $breakdown
     * @return Teaser
     */
    private static function teaser(array $breakdown): array
    {
        $best = null;
        foreach (array_keys(Categories::TITLES) as $key) {
            $row = $breakdown[$key] ?? null;
            if ($row === null || $row['total'] <= 0) {
                continue;
            }
            if ($best === null || $row['correct'] * $best['total'] > $best['correct'] * $row['total']) {
                $best = ['key' => $key, 'title' => Categories::title($key), 'correct' => $row['correct'], 'total' => $row['total']];
            }
        }
        return $best ?? throw new \LogicException('В разбивке нет ни одной категории с заданиями');
    }
}
