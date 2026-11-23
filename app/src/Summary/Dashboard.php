<?php

declare(strict_types=1);

namespace Iq\Summary;

use Iq\Experiments\Registry;
use Iq\Infra\Database;
use Iq\Infra\Time;
use Iq\Test\Categories;

/**
 * Данные дашборда: всё, кроме ленты посетителя и последних визитов, читается из сводок (daily_funnel,
 * question_stats) — маленьких таблиц, которые обновляет cron/rollup.php. Даты — по Москве (включительно).
 *
 * Люди в итогах за период считаются «посетитель-днями»: кто заходил три дня подряд, в сумме за неделю — три.
 * Уникальных за период по сводкам не получить, зато доли между шагами честные: числитель и знаменатель
 * считаются одним способом.
 */
final readonly class Dashboard
{
    /** Шаги воронки по порядку; доля «от предыдущего» считается по этой цепочке. */
    public const array STEPS = [
        'visitors', 'landing', 'quiz_start', 'q5', 'q15', 'q30_answered', 'quiz_finish', 'paywall_view', 'checkout_view', 'paid',
    ];
    private const array SUMS = [...self::STEPS, 'visits', 'revenue_kopecks'];

    public function __construct(private Database $db, private Registry $registry)
    {
    }

    /**
     * Воронка за период: итоги, доли между шагами и ряд по дням (дни без данных — нулями).
     *
     * @return array<string, mixed>
     */
    public function summary(MoscowDay $from, MoscowDay $to, ?string $source, ?string $experiment, ?string $variant): array
    {
        $sql = 'SELECT day, ' . self::sumColumns() . ' FROM daily_funnel WHERE day BETWEEN ? AND ? AND variant_key = ? AND variant = ?';
        $params = [$from->date, $to->date, $experiment ?? '', $variant ?? ''];
        if ($source !== null) {
            $sql .= ' AND source = ?';
            $params[] = $source;
        }
        /** @var array<string, array<string, int>> $byDay */
        $byDay = [];
        foreach ($this->db->all($sql . ' GROUP BY day', $params) as $r) {
            $byDay[Row::str($r, 'day')] = self::counts($r);
        }

        $days = [];
        $totals = array_fill_keys(self::SUMS, 0);
        for ($i = 0, $n = $from->daysTo($to); $i <= $n; $i++) {
            $date = $from->plusDays($i)->date;
            $counts = $byDay[$date] ?? array_fill_keys(self::SUMS, 0);
            $days[] = ['day' => $date] + $counts;
            foreach (self::SUMS as $key) {
                $totals[$key] += $counts[$key];
            }
        }

        $steps = [];
        $previous = null;
        foreach (self::STEPS as $key) {
            $steps[] = [
                'key' => $key,
                'count' => $totals[$key],
                'pct_of_previous' => $previous === null ? null : self::pct($totals[$key], $totals[$previous]),
                'pct_of_visitors' => $key === 'visitors' ? null : self::pct($totals[$key], $totals['visitors']),
            ];
            $previous = $key;
        }

        return [
            'from' => $from->date,
            'to' => $to->date,
            'source' => $source,
            'experiment' => $experiment === null ? null : "$experiment:$variant",
            'totals' => $totals + ['revenue_per_visitor_kopecks' => self::per($totals['revenue_kopecks'], $totals['visitors'])],
            'steps' => $steps,
            'days' => $days,
            'sources' => $this->knownSources($from, $to),
            'experiments' => $this->knownVariants($from, $to),
            'updated_at' => self::iso(Rollup::lastRun($this->db)),
        ];
    }

    /**
     * Таблица по источникам. Источник без посетителей (unknown: прохождения без cookie) показывается: деньги не теряются.
     *
     * @return array<string, mixed>
     */
    public function sources(MoscowDay $from, MoscowDay $to): array
    {
        $rows = [];
        foreach ($this->db->all(
            'SELECT source, ' . self::sumColumns() . " FROM daily_funnel
             WHERE day BETWEEN ? AND ? AND variant_key = '' GROUP BY source ORDER BY SUM(visitors) DESC, SUM(revenue_kopecks) DESC, source",
            [$from->date, $to->date],
        ) as $r) {
            $c = self::counts($r);
            $rows[] = [
                'source' => Row::str($r, 'source'),
                'visitors' => $c['visitors'],
                'quiz_start' => $c['quiz_start'],
                'quiz_start_pct' => self::pct($c['quiz_start'], $c['visitors']),
                'quiz_finish' => $c['quiz_finish'],
                'quiz_finish_pct' => self::pct($c['quiz_finish'], $c['visitors']),
                'paid' => $c['paid'],
                'paid_pct' => self::pct($c['paid'], $c['visitors']),
                'revenue_kopecks' => $c['revenue_kopecks'],
                'revenue_per_visitor_kopecks' => self::per($c['revenue_kopecks'], $c['visitors']),
            ];
        }
        return ['from' => $from->date, 'to' => $to->date, 'sources' => $rows, 'updated_at' => self::iso(Rollup::lastRun($this->db))];
    }

    /**
     * Эксперименты: на каждый вариант — посетители и конверсии, у не-контрольных — p-value против контроля.
     * Контроль — первый вариант в реестре (для снятых с реестра — первый по алфавиту).
     *
     * @return array<string, mixed>
     */
    public function experiments(MoscowDay $from, MoscowDay $to): array
    {
        /** @var array<string, array<string, array<string, int>>> $grouped */
        $grouped = [];
        foreach ($this->db->all(
            'SELECT variant_key, variant, ' . self::sumColumns() . " FROM daily_funnel
             WHERE day BETWEEN ? AND ? AND variant_key <> '' GROUP BY variant_key, variant",
            [$from->date, $to->date],
        ) as $r) {
            $grouped[Row::str($r, 'variant_key')][Row::str($r, 'variant')] = self::counts($r);
        }
        ksort($grouped);

        $experiments = [];
        $configured = $this->registry->active();
        foreach ($grouped as $key => $variants) {
            $key = (string) $key;
            ksort($variants);
            $order = array_keys($configured[$key] ?? []);
            $control = (string) ($order !== [] && isset($variants[$order[0]]) ? $order[0] : array_key_first($variants));
            $rows = [];
            foreach ($variants as $name => $c) {
                $name = (string) $name;
                $metrics = [];
                foreach (['quiz_start', 'quiz_finish', 'paid'] as $metric) {
                    $entry = ['count' => $c[$metric], 'rate_pct' => self::pct($c[$metric], $c['visitors']), 'p_value' => null, 'verdict' => null];
                    if ($name !== $control) {
                        $base = $variants[$control];
                        $p = TwoProportionTest::pValue($c[$metric], $c['visitors'], $base[$metric], $base['visitors']);
                        $entry['p_value'] = $p === null ? null : round($p, 4);
                        $entry['verdict'] = TwoProportionTest::verdict($c[$metric], $c['visitors'], $base[$metric], $base['visitors']);
                    }
                    $metrics[$metric] = $entry;
                }
                $rows[] = [
                    'variant' => $name,
                    'control' => $name === $control,
                    'visitors' => $c['visitors'],
                    'revenue_kopecks' => $c['revenue_kopecks'],
                    'metrics' => $metrics,
                ];
            }
            $experiments[] = ['key' => $key, 'active' => isset($configured[$key]), 'control' => $control, 'variants' => $rows];
        }
        return [
            'from' => $from->date,
            'to' => $to->date,
            'min_visitors' => TwoProportionTest::MIN_VISITORS,
            'experiments' => $experiments,
            'updated_at' => self::iso(Rollup::lastRun($this->db)),
        ];
    }

    /**
     * Отвал и время по позициям вопроса. Все 30 позиций, чтобы график не прыгал. «Дошли» = ответили + отвалились
     * на ней; доля отвала — от дошедших. Медиана и p75 за период — среднее дневных, взвешенное числом замеров
     * (точную медиану за период по дневным сводкам не получить).
     *
     * @return array<string, mixed>
     */
    public function questions(MoscowDay $from, MoscowDay $to): array
    {
        /** @var array<int, array<string, int>> $byPosition */
        $byPosition = [];
        foreach ($this->db->all(
            'SELECT position, SUM(views) AS views, SUM(answered) AS answered, SUM(dropoffs) AS dropoffs, SUM(timed) AS timed,
                    SUM(COALESCE(median_ms, 0) * timed) AS median_w, SUM(COALESCE(p75_ms, 0) * timed) AS p75_w
             FROM question_stats WHERE day BETWEEN ? AND ? GROUP BY position',
            [$from->date, $to->date],
        ) as $r) {
            $byPosition[Row::int($r, 'position')] = [
                'views' => Row::int($r, 'views'), 'answered' => Row::int($r, 'answered'), 'dropoffs' => Row::int($r, 'dropoffs'),
                'timed' => Row::int($r, 'timed'), 'median_w' => Row::int($r, 'median_w'), 'p75_w' => Row::int($r, 'p75_w'),
            ];
        }
        /** @var array<int, array<string, int>> $votes */
        $votes = [];
        foreach ($this->db->all(
            "SELECT position, category, COUNT(*) AS days FROM question_stats WHERE day BETWEEN ? AND ? AND category <> '' GROUP BY position, category",
            [$from->date, $to->date],
        ) as $r) {
            $votes[Row::int($r, 'position')][Row::str($r, 'category')] = Row::int($r, 'days');
        }

        $positions = [];
        for ($n = 1; $n <= Categories::TOTAL; $n++) {
            $c = $byPosition[$n] ?? ['views' => 0, 'answered' => 0, 'dropoffs' => 0, 'timed' => 0, 'median_w' => 0, 'p75_w' => 0];
            $category = '';
            if (isset($votes[$n])) {
                ksort($votes[$n]);
                arsort($votes[$n]);
                $category = (string) array_key_first($votes[$n]);
            }
            $reached = $c['answered'] + $c['dropoffs'];
            $positions[] = [
                'position' => $n,
                'category' => $category,
                'category_title' => Categories::TITLES[$category] ?? null,
                'views' => $c['views'],
                'answered' => $c['answered'],
                'dropoffs' => $c['dropoffs'],
                'reached' => $reached,
                'dropoff_pct' => self::pct($c['dropoffs'], $reached),
                'timed' => $c['timed'],
                'median_ms' => $c['timed'] > 0 ? intdiv($c['median_w'] + intdiv($c['timed'], 2), $c['timed']) : null,
                'p75_ms' => $c['timed'] > 0 ? intdiv($c['p75_w'] + intdiv($c['timed'], 2), $c['timed']) : null,
            ];
        }
        return ['from' => $from->date, 'to' => $to->date, 'positions' => $positions, 'updated_at' => self::iso(Rollup::lastRun($this->db))];
    }

    /**
     * Последние визиты с самым далёким шагом воронки. Это единственный отчёт, который читает сырые таблицы
     * (50 визитов по индексу started_at и два запроса по ним).
     *
     * @return array<string, mixed>
     */
    public function recent(int $limit = 50): array
    {
        $visits = $this->db->all(
            'SELECT vs.id, vs.visitor_id, vs.started_at, vs.last_at, vs.utm_source, vs.referrer_host, vs.landing_path,
                    vs.country, vs.city, vs.device, vs.os, vs.browser
             FROM visits vs JOIN visitors v ON v.id = vs.visitor_id
             WHERE v.is_bot = 0 ORDER BY vs.started_at DESC, vs.id DESC LIMIT ' . max(1, min(200, $limit)),
        );
        $ids = array_map(static fn (array $v): int => Row::int($v, 'id'), $visits);
        $visitors = array_values(array_unique(array_map(static fn (array $v): string => Row::str($v, 'visitor_id'), $visits)));

        /** @var array<int, int> $rank */
        $rank = [];
        if ($ids !== []) {
            foreach ($this->db->all(
                "SELECT visit_id, name, JSON_UNQUOTE(JSON_EXTRACT(props, '\$.screen')) AS screen FROM analytics_events
                 WHERE visit_id IN (" . self::marks($ids) . ") AND name IN ('screen_view', 'paywall_view', 'checkout_view')",
                $ids,
            ) as $e) {
                $step = match (true) {
                    Row::str($e, 'name') === 'paywall_view' => 'paywall',
                    Row::str($e, 'name') === 'checkout_view' => 'checkout',
                    Row::str($e, 'screen') === 'landing' => 'landing',
                    Row::str($e, 'screen') === 'quiz' => 'quiz',
                    Row::str($e, 'screen') === 'analyzing' => 'finish',
                    default => null,
                };
                if ($step !== null) {
                    $rank[Row::int($e, 'visit_id')] = max($rank[Row::int($e, 'visit_id')] ?? 0, self::RANK[$step]);
                }
            }
        }
        /** @var array<string, list<string>> $payments */
        $payments = [];
        if ($visitors !== []) {
            foreach ($this->db->all(
                "SELECT s.visitor_id, p.created_at FROM payments p JOIN test_sessions s ON s.id = p.session_id
                 WHERE p.status = 'succeeded' AND s.visitor_id IN (" . self::marks($visitors) . ')',
                $visitors,
            ) as $p) {
                $payments[Row::str($p, 'visitor_id')][] = Row::str($p, 'created_at');
            }
        }

        $items = [];
        foreach ($visits as $v) {
            $id = Row::int($v, 'id');
            $started = Row::str($v, 'started_at');
            $ended = Time::toDb(Time::fromDb(Row::str($v, 'last_at'))->modify('+' . self::PAY_SLACK_SECONDS . ' seconds'));
            $paid = false;
            foreach ($payments[Row::str($v, 'visitor_id')] ?? [] as $at) {
                $paid = $paid || ($at >= $started && $at <= $ended);
            }
            $items[] = [
                'id' => $id,
                'visitor_id' => Row::str($v, 'visitor_id'),
                'started_at' => Time::toIso(Time::fromDb($started)),
                'source' => FunnelRollup::sourceOf(Row::strOrNull($v, 'utm_source'), Row::strOrNull($v, 'referrer_host')),
                'landing_path' => Row::str($v, 'landing_path'),
                'country' => Row::strOrNull($v, 'country'),
                'city' => Row::strOrNull($v, 'city'),
                'device' => Row::str($v, 'device'),
                'os' => Row::str($v, 'os'),
                'browser' => Row::str($v, 'browser'),
                'step' => self::FURTHEST[$paid ? count(self::FURTHEST) - 1 : ($rank[$id] ?? 0)],
            ];
        }
        return ['visits' => $items];
    }

    /** Шаги от меньшего к большему: индекс — ранг. */
    public const array FURTHEST = ['visit', 'landing', 'quiz', 'finish', 'paywall', 'checkout', 'paid'];
    private const array RANK = ['visit' => 0, 'landing' => 1, 'quiz' => 2, 'finish' => 3, 'paywall' => 4, 'checkout' => 5, 'paid' => 6];
    /** Платёж может прийти чуть позже последней пачки событий визита. */
    private const int PAY_SLACK_SECONDS = 60;

    /** @return list<string> источники периода (для фильтра в UI), самые крупные первыми */
    private function knownSources(MoscowDay $from, MoscowDay $to): array
    {
        $out = [];
        foreach ($this->db->all(
            "SELECT source FROM daily_funnel WHERE day BETWEEN ? AND ? AND variant_key = '' GROUP BY source ORDER BY SUM(visitors) DESC, source LIMIT 50",
            [$from->date, $to->date],
        ) as $r) {
            $out[] = Row::str($r, 'source');
        }
        return $out;
    }

    /** @return list<string> «ключ:вариант» за период (для фильтра в UI) */
    private function knownVariants(MoscowDay $from, MoscowDay $to): array
    {
        $out = [];
        foreach ($this->db->all(
            "SELECT DISTINCT variant_key, variant FROM daily_funnel WHERE day BETWEEN ? AND ? AND variant_key <> '' ORDER BY variant_key, variant",
            [$from->date, $to->date],
        ) as $r) {
            $out[] = Row::str($r, 'variant_key') . ':' . Row::str($r, 'variant');
        }
        return $out;
    }

    private static function sumColumns(): string
    {
        return implode(', ', array_map(static fn (string $c): string => "SUM($c) AS $c", self::SUMS));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, int>
     */
    private static function counts(array $row): array
    {
        $out = [];
        foreach (self::SUMS as $key) {
            $out[$key] = Row::int($row, $key);
        }
        return $out;
    }

    /** Доля в процентах с одним знаком; null — делить не на что. */
    public static function pct(int $part, int $whole): ?float
    {
        return $whole > 0 ? round($part * 100 / $whole, 1) : null;
    }

    /** Целых копеек на одного; null — делить не на что. */
    private static function per(int $total, int $count): ?int
    {
        return $count > 0 ? (int) round($total / $count) : null;
    }

    private static function iso(?string $db): ?string
    {
        return $db === null ? null : Time::toIso(Time::fromDb($db));
    }

    /** @param list<int|string> $values */
    private static function marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
