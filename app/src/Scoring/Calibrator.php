<?php

declare(strict_types=1);

namespace Iq\Scoring;

/**
 * Калибровка сложности заданий по накопленным ответам (порт app/calibrate.py).
 *
 * Сложности заданы экспертно, поэтому шкала может быть сдвинута. Для каждого типа задания берётся
 * реальная доля решивших и подбирается сложность, при которой модель предсказывает эту долю.
 * Допущение: участники распределены как N(0, 1).
 */
final class Calibrator
{
    public const int MIN_RESPONSES = 30; // меньше — данных мало, остаётся экспертная оценка
    public const int PRIOR_WEIGHT = 30; // экспертная оценка весит как столько же ответов
    public const int MIN_SECONDS = 120; // быстрее 30 заданий не решить — клики наугад, не берём
    public const float LIMIT = 3.5;

    /** @var list<float>|null */
    private static ?array $weights = null;

    /** Какая доля участников N(0, 1) решит задание сложности $b (с учётом угадывания). */
    public static function expectedPassRate(float $b, float $guess): float
    {
        $weights = self::weights();
        $solved = 0.0;
        foreach (Model::grid() as $i => $theta) {
            $solved += $weights[$i] * Model::probability($theta, $b, $guess);
        }
        return $solved / array_sum($weights);
    }

    /** Обратная задача: сложность, при которой ожидаемая доля решивших равна наблюдаемой. */
    public static function difficultyFromPassRate(float $rate, float $guess): float
    {
        $low = -self::LIMIT;
        $high = self::LIMIT;
        for ($i = 0; $i < 40; $i++) { // доля решивших монотонно падает с ростом сложности — делим отрезок пополам
            $middle = ($low + $high) / 2;
            if (self::expectedPassRate($middle, $guess) > $rate) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }
        return ($low + $high) / 2;
    }

    /**
     * Сводка по типам заданий: сколько раз встречалось, сколько раз решено.
     * Принимает любой итерируемый набор — можно подавать построчно из БД.
     *
     * @param iterable<array{0: list<array<mixed>>, 1: array<array-key, mixed>}> $sessions пары [questions, answers]
     * @return array<string, array{total: int, correct: int, guess: float, prior: float}>
     */
    public static function collect(iterable $sessions): array
    {
        $stats = [];
        foreach ($sessions as [$questions, $answers]) {
            foreach ($questions as $q) {
                if (!isset($q['kind']) || !is_string($q['kind'])) {
                    continue;
                }
                $options = $q['options'] ?? null;
                $count = is_array($options) ? count($options) : (is_int($options) ? $options : 0);
                if ($count < 1) {
                    continue;
                }
                $kind = $q['kind'];
                $stats[$kind] ??= ['total' => 0, 'correct' => 0, 'guess' => 0.0, 'prior' => 0.0];
                $stats[$kind]['total']++;
                $id = $q['id'] ?? null;
                if ((is_string($id) || is_int($id)) && array_key_exists($id, $answers) && $answers[$id] === ($q['correct'] ?? null)) {
                    $stats[$kind]['correct']++;
                }
                $stats[$kind]['guess'] += 1 / $count;
                $level = $q['difficulty'] ?? null;
                if (is_int($level) && isset(Model::DIFFICULTY[$level])) {
                    $stats[$kind]['prior'] = Model::DIFFICULTY[$level];
                }
            }
        }
        return $stats;
    }

    /**
     * Новые сложности для типов, по которым набралось достаточно ответов.
     *
     * @param array<string, array{total: int, correct: int, guess: float, prior: float}> $stats
     * @return array<string, array{difficulty: float, responses: int, pass_rate: float, prior: float}>
     */
    public static function calibrate(array $stats): array
    {
        $out = [];
        foreach ($stats as $kind => $row) {
            $n = $row['total'];
            if ($n < self::MIN_RESPONSES) {
                continue;
            }
            $rate = $row['correct'] / $n;
            $observed = self::difficultyFromPassRate($rate, $row['guess'] / $n);
            $blended = ($n * $observed + self::PRIOR_WEIGHT * $row['prior']) / ($n + self::PRIOR_WEIGHT);
            // Как round() в Python — к чётному.
            $out[$kind] = [
                'difficulty' => round($blended, 3, PHP_ROUND_HALF_EVEN),
                'responses' => $n,
                'pass_rate' => round($rate, 4, PHP_ROUND_HALF_EVEN),
                'prior' => $row['prior'],
            ];
        }
        return $out;
    }

    /** @return list<float> */
    private static function weights(): array
    {
        return self::$weights ??= array_map(static fn (float $t): float => exp(-$t * $t / 2), Model::grid());
    }
}
