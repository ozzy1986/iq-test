<?php

declare(strict_types=1);

namespace Iq\Summary;

use DateTimeImmutable;
use Iq\Infra\Database;
use Iq\Infra\Time;
use Iq\Test\Categories;

/**
 * Отвал и время по позициям вопроса за день по Москве (таблица question_stats). Боты не учитываются.
 * Позиция — номер задания в прохождении (id задания q<N> — это и есть позиция, задания идут по порядку).
 *
 *  - views     — посетители, увидевшие позицию: уникальные visitor_id среди событий question_view (analytics_events.at
 *                в D), позиция — props.n;
 *  - answered  — прохождения, созданные в D, где на задание этой позиции есть ответ;
 *  - dropoffs  — прохождения, созданные в D, которые не завершены, старше ABANDON_AFTER_HOURS часов (человек точно
 *                ушёл, а не отвечает прямо сейчас) и у которых последний отвеченный номер = позиция − 1, то есть
 *                человек дошёл до этой позиции и остановился на ней (прохождение без ответов — отвал на позиции 1).
 *                Не ответившие на 30-е задание, но ответившие на все 30, в отвал не входят (позиции 31 нет);
 *  - timed, median_ms, p75_ms — замеры question_timings прохождений, созданных в D, с ответом и ненулевым временем
 *                (0 присылает старый клиент без ms); перцентиль — «ближайший ранг»: элемент с номером ceil(p·n) по
 *                возрастанию, так что медиана чётной выборки — нижний из двух средних;
 *  - category  — самая частая категория задания на этой позиции в прохождениях дня (между прохождениями позиция
 *                в пределах одной сложности перемешана), при равенстве — первая по алфавиту.
 */
final readonly class QuestionRollup
{
    public const int ABANDON_AFTER_HOURS = 2;

    public function __construct(private Database $db)
    {
    }

    /**
     * @return list<array{day: string, position: int, category: string, views: int, answered: int, dropoffs: int,
     *     timed: int, median_ms: int|null, p75_ms: int|null}>
     */
    public function compute(MoscowDay $day, DateTimeImmutable $now): array
    {
        $from = $day->startUtc();
        $to = $day->endUtc();
        $abandonedBefore = Time::toDb($now->modify('-' . self::ABANDON_AFTER_HOURS . ' hours'));
        $total = Categories::TOTAL;

        /** @var array<int, int> $answered */
        $answered = [];
        /** @var array<int, int> $dropoffs */
        $dropoffs = [];
        foreach ($this->db->all(
            'SELECT s.status, s.created_at, s.answers
             FROM test_sessions s LEFT JOIN visitors v ON v.id = s.visitor_id
             WHERE s.created_at >= ? AND s.created_at < ? AND COALESCE(v.is_bot, 0) = 0',
            [$from, $to],
        ) as $r) {
            $last = 0;
            $answers = json_decode(Row::str($r, 'answers'), true);
            foreach (is_array($answers) ? array_keys($answers) : [] as $qid) {
                $position = self::position((string) $qid);
                if ($position >= 1 && $position <= $total) {
                    $answered[$position] = ($answered[$position] ?? 0) + 1;
                    $last = max($last, $position);
                }
            }
            $finished = Row::str($r, 'status') === 'finished';
            if (!$finished && Row::str($r, 'created_at') < $abandonedBefore && $last < $total) {
                $dropoffs[$last + 1] = ($dropoffs[$last + 1] ?? 0) + 1;
            }
        }

        /** @var array<int, int> $views */
        $views = [];
        foreach ($this->db->all(
            "SELECT CAST(JSON_UNQUOTE(JSON_EXTRACT(e.props, '$.n')) AS UNSIGNED) AS pos, COUNT(DISTINCT e.visitor_id) AS n
             FROM analytics_events e JOIN visitors v ON v.id = e.visitor_id
             WHERE e.name = 'question_view' AND e.at >= ? AND e.at < ? AND v.is_bot = 0
             GROUP BY pos",
            [$from, $to],
        ) as $r) {
            $views[Row::int($r, 'pos')] = Row::int($r, 'n');
        }

        /** @var array<int, list<int>> $times */
        $times = [];
        foreach ($this->db->all(
            'SELECT t.question_id, t.ms_active
             FROM question_timings t JOIN test_sessions s ON s.id = t.session_id LEFT JOIN visitors v ON v.id = s.visitor_id
             WHERE s.created_at >= ? AND s.created_at < ? AND COALESCE(v.is_bot, 0) = 0
               AND t.answers_count > 0 AND t.ms_active > 0',
            [$from, $to],
        ) as $r) {
            $position = self::position(Row::str($r, 'question_id'));
            if ($position >= 1 && $position <= $total) {
                $times[$position][] = Row::int($r, 'ms_active');
            }
        }

        $categories = $this->categories($from, $to);

        $out = [];
        for ($position = 1; $position <= $total; $position++) {
            $sample = $times[$position] ?? [];
            sort($sample);
            $row = [
                'day' => $day->date,
                'position' => $position,
                'category' => $categories[$position] ?? '',
                'views' => $views[$position] ?? 0,
                'answered' => $answered[$position] ?? 0,
                'dropoffs' => $dropoffs[$position] ?? 0,
                'timed' => count($sample),
                'median_ms' => self::percentile($sample, 50),
                'p75_ms' => self::percentile($sample, 75),
            ];
            if ($row['views'] + $row['answered'] + $row['dropoffs'] + $row['timed'] > 0) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** Номер позиции из id задания «q17»; не по формату — 0. */
    private static function position(string $questionId): int
    {
        return preg_match('/^q(\d{1,3})$/D', $questionId, $m) === 1 ? (int) $m[1] : 0;
    }

    /**
     * Перцентиль «ближайший ранг» по отсортированной выборке.
     *
     * @param list<int> $sorted
     */
    public static function percentile(array $sorted, int $p): ?int
    {
        $n = count($sorted);
        return $n === 0 ? null : $sorted[(int) ceil($p * $n / 100) - 1];
    }

    /**
     * Самая частая категория по позициям.
     *
     * @return array<int, string>
     */
    private function categories(string $from, string $to): array
    {
        /** @var array<int, array<string, int>> $count */
        $count = [];
        foreach ($this->db->all(
            "SELECT jt.pos AS pos, jt.cat AS cat, COUNT(*) AS n
             FROM test_sessions s
             CROSS JOIN JSON_TABLE(s.questions, '\$[*]' COLUMNS (pos FOR ORDINALITY, cat VARCHAR(16) PATH '\$.cat')) jt
             LEFT JOIN visitors v ON v.id = s.visitor_id
             WHERE s.created_at >= ? AND s.created_at < ? AND COALESCE(v.is_bot, 0) = 0
             GROUP BY jt.pos, jt.cat",
            [$from, $to],
        ) as $r) {
            $count[Row::int($r, 'pos')][Row::str($r, 'cat')] = Row::int($r, 'n');
        }
        $best = [];
        foreach ($count as $position => $byCategory) {
            ksort($byCategory);
            arsort($byCategory);  // стабильна с PHP 8: при равенстве остаётся алфавитный порядок
            $best[$position] = (string) array_key_first($byCategory);
        }
        return $best;
    }
}
