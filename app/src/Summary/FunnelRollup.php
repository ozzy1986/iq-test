<?php

declare(strict_types=1);

namespace Iq\Summary;

use Iq\Infra\Database;
use Iq\Test\Categories;

/**
 * Воронка за один день по Москве (таблица daily_funnel). Боты (visitors.is_bot = 1) не учитываются нигде.
 *
 * Единица счёта — «участник»: посетитель (cookie), а прохождение без cookie посетителя — само по себе (иначе
 * его деньги пропали бы из итога). Каждый шаг считает участников один раз, сколько бы раз они его ни повторили.
 *
 * Шаги (все — за день D по Москве):
 *  - visitors      — посетители с визитом, начатым в D (visits.started_at);
 *  - visits        — сами визиты, начатые в D;
 *  - landing       — участники с событием screen_view со screen = landing (analytics_events.at в D);
 *  - quiz_start    — участники с прохождением, созданным в D (test_sessions.created_at);
 *  - q5/q15/q30_answered — из них те, у кого в прохождении, созданном в D, не меньше 5 / 15 / 30 ответов;
 *  - quiz_finish   — те, у кого прохождение, созданное в D, завершено (status = finished; завершить можно позже,
 *                    пересчёт вчерашнего дня это подхватит);
 *  - paywall_view / checkout_view — участники с событиями analytics_events paywall_view / checkout_view в D;
 *  - paid          — участники с успешным платежом (payments.status = succeeded), созданным в D;
 *  - revenue_kopecks — сумма таких платежей, копейки.
 * Оплата привязана к дню платежа, остальные шаги прохождения — к дню его начала; у прохождения, начатого
 * в 23:59 и оплаченного в 00:01, оплата попадёт в следующий день. На итогах за неделю это не заметно.
 *
 * Источник участника в этот день: utm_source первого визита дня, иначе реферер (хост), иначе «direct». Нет визита
 * в этот день — берётся последний более ранний; нет визитов вообще (прохождение без cookie) — «unknown». Источник —
 * в нижнем регистре; сверх MAX_SOURCES самых больших источников остальные сливаются в «other» (utm_source
 * присылает кто угодно, таблица не должна расти от мусора).
 *
 * Срезы по вариантам: для каждого назначенного посетителю варианта эксперимента (experiment_assignments) —
 * отдельная строка (variant_key, variant) с теми же шагами только по этим посетителям. variant_key = '' —
 * все посетители (в сумме по источникам — итог дня). Прохождения без cookie в срезы не попадают.
 */
final readonly class FunnelRollup
{
    public const int MAX_SOURCES = 50;
    public const string DIRECT = 'direct';
    public const string UNKNOWN = 'unknown';
    public const string OTHER = 'other';
    private const int CHUNK = 500;
    private const int SOURCE_LENGTH = 64;
    private const string SESSION_PREFIX = 'session:';

    public function __construct(private Database $db)
    {
    }

    /** @return list<FunnelRow> */
    public function compute(MoscowDay $day): array
    {
        $from = $day->startUtc();
        $to = $day->endUtc();

        /** @var array<string, Person> $people */
        $people = [];
        /** @var array<string, string> $daySource источник первого визита дня по посетителю */
        $daySource = [];
        foreach ($this->db->all(
            'SELECT vs.visitor_id, vs.utm_source, vs.referrer_host
             FROM visits vs JOIN visitors v ON v.id = vs.visitor_id
             WHERE vs.started_at >= ? AND vs.started_at < ? AND v.is_bot = 0
             ORDER BY vs.id',
            [$from, $to],
        ) as $r) {
            $id = Row::str($r, 'visitor_id');
            $daySource[$id] ??= self::sourceOf(Row::strOrNull($r, 'utm_source'), Row::strOrNull($r, 'referrer_host'));
            $person = $people[$id] ??= new Person();
            $person->visitor = true;
            $person->visits++;
        }

        foreach ($this->db->all(
            "SELECT DISTINCT e.visitor_id, e.name, JSON_UNQUOTE(JSON_EXTRACT(e.props, '$.screen')) AS screen
             FROM analytics_events e JOIN visitors v ON v.id = e.visitor_id
             WHERE e.name IN ('screen_view', 'paywall_view', 'checkout_view') AND e.at >= ? AND e.at < ? AND v.is_bot = 0",
            [$from, $to],
        ) as $r) {
            $name = Row::str($r, 'name');
            $person = $people[Row::str($r, 'visitor_id')] ??= new Person();
            match (true) {
                $name === 'screen_view' => $person->landing = $person->landing || Row::str($r, 'screen') === 'landing',
                $name === 'paywall_view' => $person->paywall = true,
                default => $person->checkout = true,
            };
        }

        foreach ($this->db->all(
            'SELECT s.id, s.visitor_id, s.status, JSON_LENGTH(s.answers) AS answered
             FROM test_sessions s LEFT JOIN visitors v ON v.id = s.visitor_id
             WHERE s.created_at >= ? AND s.created_at < ? AND COALESCE(v.is_bot, 0) = 0',
            [$from, $to],
        ) as $r) {
            $person = $people[self::key($r)] ??= new Person();
            $answered = Row::int($r, 'answered');
            $person->quizStart = true;
            $person->q5 = $person->q5 || $answered >= 5;
            $person->q15 = $person->q15 || $answered >= 15;
            $person->q30 = $person->q30 || $answered >= Categories::TOTAL;
            $person->quizFinish = $person->quizFinish || Row::str($r, 'status') === 'finished';
        }

        foreach ($this->db->all(
            "SELECT p.amount, s.id, s.visitor_id
             FROM payments p JOIN test_sessions s ON s.id = p.session_id LEFT JOIN visitors v ON v.id = s.visitor_id
             WHERE p.status = 'succeeded' AND p.created_at >= ? AND p.created_at < ? AND COALESCE(v.is_bot, 0) = 0",
            [$from, $to],
        ) as $r) {
            $person = $people[self::key($r)] ??= new Person();
            $person->paid = true;
            $person->revenue += Row::int($r, 'amount');
        }

        $ids = array_map('strval', array_keys($people));
        $sources = self::capSources($this->sources($ids, $daySource, $from));
        return $this->aggregate($day, $people, $sources, $this->variants($ids));
    }

    /**
     * Участник: посетитель, а без cookie — само прохождение.
     *
     * @param array<string, mixed> $row
     */
    private static function key(array $row): string
    {
        return Row::strOrNull($row, 'visitor_id') ?? self::SESSION_PREFIX . Row::str($row, 'id');
    }

    public static function sourceOf(?string $utm, ?string $referrer): string
    {
        foreach ([$utm, $referrer] as $candidate) {
            $value = $candidate === null ? '' : mb_strtolower(trim($candidate));
            if ($value !== '') {
                return mb_substr($value, 0, self::SOURCE_LENGTH);
            }
        }
        return self::DIRECT;
    }

    /**
     * Источник каждого участника: первый визит дня, иначе последний более ранний, иначе unknown.
     *
     * @param list<string> $ids
     * @param array<string, string> $daySource
     * @return array<string, string>
     */
    private function sources(array $ids, array $daySource, string $before): array
    {
        $out = [];
        $missing = [];
        foreach ($ids as $id) {
            if (str_starts_with($id, self::SESSION_PREFIX)) {
                $out[$id] = self::UNKNOWN;
            } elseif (isset($daySource[$id])) {
                $out[$id] = $daySource[$id];
            } else {
                $missing[] = $id;
            }
        }
        foreach (array_chunk($missing, self::CHUNK) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->db->all(
                "SELECT vs.visitor_id, vs.utm_source, vs.referrer_host
                 FROM visits vs JOIN (SELECT visitor_id, MAX(id) AS last_id FROM visits WHERE visitor_id IN ($marks) AND started_at < ? GROUP BY visitor_id) m
                      ON vs.id = m.last_id",
                [...$chunk, $before],
            ) as $r) {
                $out[Row::str($r, 'visitor_id')] = self::sourceOf(Row::strOrNull($r, 'utm_source'), Row::strOrNull($r, 'referrer_host'));
            }
        }
        foreach ($missing as $id) {
            $out[$id] ??= self::UNKNOWN;
        }
        return $out;
    }

    /**
     * Самые большие источники остаются, остальные — «other».
     *
     * @param array<string, string> $sources
     * @return array<string, string>
     */
    private static function capSources(array $sources): array
    {
        $size = array_count_values($sources);
        if (count($size) <= self::MAX_SOURCES) {
            return $sources;
        }
        uksort($size, static fn (string $a, string $b): int => [$size[$b], $a] <=> [$size[$a], $b]);
        $keep = array_flip(array_slice(array_keys($size), 0, self::MAX_SOURCES - 1));
        return array_map(static fn (string $s): string => isset($keep[$s]) || $s === self::OTHER ? $s : self::OTHER, $sources);
    }

    /**
     * Варианты экспериментов по посетителям.
     *
     * @param list<string> $ids
     * @return array<string, list<array{string, string}>> посетитель ⇒ [[эксперимент, вариант], …]
     */
    private function variants(array $ids): array
    {
        $real = array_values(array_filter($ids, static fn (string $id): bool => !str_starts_with($id, self::SESSION_PREFIX)));
        $out = [];
        foreach (array_chunk($real, self::CHUNK) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            foreach ($this->db->all(
                "SELECT visitor_id, experiment, variant FROM experiment_assignments WHERE visitor_id IN ($marks) ORDER BY experiment",
                $chunk,
            ) as $r) {
                $out[Row::str($r, 'visitor_id')][] = [Row::str($r, 'experiment'), Row::str($r, 'variant')];
            }
        }
        return $out;
    }

    /**
     * @param array<string, Person> $people
     * @param array<string, string> $sources
     * @param array<string, list<array{string, string}>> $variants
     * @return list<FunnelRow>
     */
    private function aggregate(MoscowDay $day, array $people, array $sources, array $variants): array
    {
        /** @var array<string, FunnelRow> $rows */
        $rows = [];
        foreach ($people as $id => $person) {
            $id = (string) $id;
            $source = $sources[$id] ?? self::UNKNOWN;
            foreach ([['', ''], ...($variants[$id] ?? [])] as [$experiment, $variant]) {
                $rows["$experiment|$variant|$source"] ??= new FunnelRow($day->date, $source, $experiment, $variant);
                $rows["$experiment|$variant|$source"]->add($person);
            }
        }
        ksort($rows);
        return array_values($rows);
    }
}
