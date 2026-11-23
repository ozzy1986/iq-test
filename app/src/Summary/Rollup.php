<?php

declare(strict_types=1);

namespace Iq\Summary;

use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Time;

/**
 * Пересчёт сводок (cron/rollup.php, раз в 5 минут). Каждый день пересчитывается целиком и независимо:
 * чтение из сырых таблиц, затем в одной короткой транзакции DELETE + INSERT строк этого дня. Повторный запуск
 * даёт тот же результат (идемпотентно), читатели видят либо старый день, либо новый.
 * Обычно пересчитываются сегодня и вчера (вчерашние прохождения могут дозавершиться, оплата — прийти после
 * полуночи); `--days=N` — наполнить N дней назад, например, после выкладки.
 */
final readonly class Rollup
{
    public const int DEFAULT_DAYS = 2;
    public const int MAX_DAYS = 400;
    private const int INSERT_CHUNK = 200;
    private const string STATE = 'rollup';

    public function __construct(
        private Database $db,
        private Clock $clock,
        private FunnelRollup $funnel,
        private QuestionRollup $questions,
    ) {
    }

    /**
     * @return array{days: list<string>, funnel_rows: int, question_rows: int}|null null — другой экземпляр уже работает
     */
    public function run(int $days = self::DEFAULT_DAYS): ?array
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new \InvalidArgumentException('Число дней — от 1 до ' . self::MAX_DAYS);
        }
        // Два пересчёта одновременно (запоздавший cron) только мешали бы друг другу: второй просто уходит.
        $lock = $this->db->lockName('rollup');
        if (Row::int($this->db->one('SELECT GET_LOCK(?, 0) AS ok', [$lock]) ?? [], 'ok') !== 1) {
            return null;
        }
        try {
            $now = $this->clock->now();
            $today = MoscowDay::containing($now);
            $summary = ['days' => [], 'funnel_rows' => 0, 'question_rows' => 0];
            for ($back = 0; $back < $days; $back++) {
                $day = $today->plusDays(-$back);
                $funnel = $this->funnel->compute($day);
                $questions = $this->questions->compute($day, $now);
                $this->db->transaction(function () use ($day, $funnel, $questions): void {
                    $this->replaceFunnel($day, $funnel);
                    $this->replaceQuestions($day, $questions);
                });
                $summary['days'][] = $day->date;
                $summary['funnel_rows'] += count($funnel);
                $summary['question_rows'] += count($questions);
            }
            $this->db->run(
                'INSERT INTO rollup_state (name, updated_at) VALUES (?, ?) ON DUPLICATE KEY UPDATE updated_at = VALUES(updated_at)',
                [self::STATE, Time::toDb($this->clock->now())],
            );
            return $summary;
        } finally {
            $this->db->run('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** @param list<FunnelRow> $rows */
    private function replaceFunnel(MoscowDay $day, array $rows): void
    {
        $this->db->run('DELETE FROM daily_funnel WHERE day = ?', [$day->date]);
        foreach (array_chunk($rows, self::INSERT_CHUNK) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                array_push($values, ...$row->values());
            }
            $this->db->run(
                'INSERT INTO daily_funnel (day, source, variant_key, variant, visitors, visits, landing, quiz_start, q5, q15,
                     q30_answered, quiz_finish, paywall_view, checkout_view, paid, revenue_kopecks) VALUES '
                . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')),
                $values,
            );
        }
    }

    /**
     * @param list<array{day: string, position: int, category: string, views: int, answered: int, dropoffs: int,
     *     timed: int, median_ms: int|null, p75_ms: int|null}> $rows
     */
    private function replaceQuestions(MoscowDay $day, array $rows): void
    {
        $this->db->run('DELETE FROM question_stats WHERE day = ?', [$day->date]);
        foreach ($rows as $row) {
            $this->db->run(
                'INSERT INTO question_stats (day, position, category, views, answered, dropoffs, timed, median_ms, p75_ms)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                array_values($row),
            );
        }
    }

    /** Когда сводки пересчитывались в последний раз; null — ещё ни разу. */
    public static function lastRun(Database $db): ?string
    {
        return Row::strOrNull($db->one('SELECT updated_at FROM rollup_state WHERE name = ?', [self::STATE]) ?? [], 'updated_at');
    }
}
