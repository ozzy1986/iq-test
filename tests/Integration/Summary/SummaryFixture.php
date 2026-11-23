<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Summary;

use Iq\Infra\Database;

/**
 * Данные для проверки сводок и дашборда: все числа в тестах выводятся из этого набора вручную.
 * Время — UTC. День 22 ноября по Москве = от 2026-11-21 21:00:00 до 2026-11-22 21:00:00 UTC.
 *
 * Сегодня (22.11, «сейчас» 2026-11-22 15:00 UTC):
 *  V1  utm tg, smoke=a:  визит 08:00, лендинг, прохождение S1 (30 ответов, завершено), paywall, checkout, платёж 2900.
 *  V2  utm tg, smoke=b:  визит 09:00, лендинг, S2 (10 ответов, не завершено, старое) — отвал на вопросе 11.
 *  V3  реферер T.me, smoke=a: два визита (10:00, 11:00), лендинг, прохождений нет.
 *  V4  прямой, smoke=b:  визит 10:30, лендинг, S4 (3 ответа, начато 14:30 — ещё идёт, не отвал).
 *  V5  без визита сегодня (визит вчера с utm tg), smoke=a: S5 (30, завершено), платёж 2900, платёж-неудача не считается.
 *  V6  прямой, визит ровно 2026-11-21 21:00:00 (первая секунда дня), без активности.
 *  V7  визит ровно 2026-11-22 21:00:00 — это уже 23.11, сегодня не считается.
 *  BOT бот: визит, прохождение, платёж — нигде не учитывается.
 *  S6  прохождение без cookie посетителя: 5 ответов, начато 12:30 (отвал на вопросе 6), платёж 39900.
 */
final class SummaryFixture
{
    public const string NOW = '2026-11-22 15:00:00.000';
    public const string DAY = '2026-11-22';

    public const string V1 = '00000000-0000-4000-8000-000000000001';
    public const string V2 = '00000000-0000-4000-8000-000000000002';
    public const string V3 = '00000000-0000-4000-8000-000000000003';
    public const string V4 = '00000000-0000-4000-8000-000000000004';
    public const string V5 = '00000000-0000-4000-8000-000000000005';
    public const string V6 = '00000000-0000-4000-8000-000000000006';
    public const string V7 = '00000000-0000-4000-8000-000000000007';
    public const string BOT = '00000000-0000-4000-8000-0000000000b0';

    private static int $payments = 0;
    public int $visitCount = 0;
    private int $session = 0;

    public function __construct(private readonly Database $db)
    {
    }

    public static function sessionId(int $n): string
    {
        return sprintf('10000000-0000-4000-8000-%012d', $n);
    }

    public function visitor(string $id, bool $bot = false, string $seen = '2026-11-01 00:00:00'): void
    {
        $this->db->run(
            'INSERT INTO visitors (id, first_seen, last_seen, is_bot) VALUES (?, ?, ?, ?)',
            [$id, $seen, $seen, $bot ? 1 : 0],
        );
    }

    /** @return int id визита */
    public function visit(
        string $visitor,
        string $at,
        ?string $utm = null,
        ?string $referrer = null,
        string $device = 'mobile',
        ?string $country = null,
        ?string $city = null,
        string $path = '/',
    ): int {
        $this->db->run(
            "INSERT INTO visits (visitor_id, started_at, last_at, landing_path, referrer_host, utm_source, country, city, device, os, browser, screen_w, events)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'android', 'chrome', 390, 1)",
            [$visitor, $at, $at, $path, $referrer, $utm, $country, $city, $device],
        );
        $this->visitCount++;
        return $this->db->lastInsertId();
    }

    /** @param array<string, string|int>|null $props */
    public function event(int $visit, string $visitor, string $at, string $name, ?array $props = null): void
    {
        $this->db->run(
            'INSERT INTO analytics_events (visit_id, visitor_id, at, name, props) VALUES (?, ?, ?, ?, ?)',
            [$visit, $visitor, $at, $name, $props === null ? null : json_encode($props, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * @param array<int, string> $categories категории по позициям (остальные — pattern)
     * @return string id прохождения
     */
    public function session(?string $visitor, string $createdAt, int $answers, bool $finished = false, array $categories = []): string
    {
        $id = self::sessionId(++$this->session);
        $questions = [];
        $given = [];
        for ($n = 1; $n <= 30; $n++) {
            $questions[] = ['id' => "q$n", 'cat' => $categories[$n] ?? 'pattern'];
            if ($n <= $answers) {
                $given["q$n"] = 0;
            }
        }
        $this->db->run(
            'INSERT INTO test_sessions (id, profile_id, visitor_id, created_at, finished_at, status, questions, answers) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id, sprintf('20000000-0000-4000-8000-%012d', $this->session), $visitor, $createdAt,
                $finished ? $createdAt : null, $finished ? 'finished' : 'started',
                json_encode($questions, JSON_THROW_ON_ERROR), $given === [] ? '{}' : json_encode($given, JSON_THROW_ON_ERROR),
            ],
        );
        return $id;
    }

    public function timing(string $session, int $position, int $ms, int $count = 1): void
    {
        $this->db->run(
            'INSERT INTO question_timings (session_id, question_id, ms_active, answers_count) VALUES (?, ?, ?, ?)',
            [$session, "q$position", $ms, $count],
        );
    }

    public function payment(string $session, string $at, int $amount, string $status = 'succeeded'): void
    {
        $n = ++self::$payments;
        $this->db->run(
            "INSERT INTO payments (session_id, profile_id, created_at, amount, provider, idempotency_key, status)
             VALUES (?, ?, ?, ?, 'mock', ?, ?)",
            [$session, sprintf('20000000-0000-4000-8000-%012d', 9000 + $n), $at, $amount, sprintf('30000000-0000-4000-8000-%012d', $n), $status],
        );
    }

    public function assign(string $visitor, string $experiment, string $variant): void
    {
        $this->db->run(
            "INSERT INTO experiment_assignments (visitor_id, experiment, variant, assigned_at) VALUES (?, ?, ?, '2026-11-01 00:00:00')",
            [$visitor, $experiment, $variant],
        );
    }

    /** Набор из описания класса. */
    public function standard(): void
    {
        foreach ([self::V1, self::V2, self::V3, self::V4, self::V5, self::V6, self::V7] as $v) {
            $this->visitor($v);
        }
        $this->visitor(self::BOT, bot: true);
        foreach ([[self::V1, 'a'], [self::V2, 'b'], [self::V3, 'a'], [self::V4, 'b'], [self::V5, 'a']] as [$v, $variant]) {
            $this->assign($v, 'smoke', $variant);
        }

        // Вчерашний визит V5: сегодня активности без визита берут источник отсюда.
        $this->visit(self::V5, '2026-11-21 09:00:00', utm: 'tg');

        $v1 = $this->visit(self::V1, '2026-11-22 08:00:00', utm: 'TG ', country: 'RU', city: 'Москва');
        $v2 = $this->visit(self::V2, '2026-11-22 09:00:00', utm: 'tg', device: 'desktop', country: 'RU');
        $v3a = $this->visit(self::V3, '2026-11-22 10:00:00', referrer: 't.me');
        $this->visit(self::V3, '2026-11-22 11:00:00', referrer: 't.me');
        $v4 = $this->visit(self::V4, '2026-11-22 10:30:00');
        $this->visit(self::V6, '2026-11-21 21:00:00');
        $this->visit(self::V7, '2026-11-22 21:00:00');
        $bot = $this->visit(self::BOT, '2026-11-22 08:00:00', utm: 'tg');
        $this->db->run("UPDATE visits SET last_at = '2026-11-22 08:25:00' WHERE id = ?", [$v1]);  // визит V1 длился до оплаты

        foreach ([[$v1, self::V1, '08:00:30'], [$v2, self::V2, '09:00:30'], [$v3a, self::V3, '10:00:30'], [$v4, self::V4, '10:30:30'], [$bot, self::BOT, '08:00:30']] as [$visit, $visitor, $time]) {
            $this->event($visit, $visitor, "2026-11-22 $time", 'screen_view', ['screen' => 'landing']);
        }
        $this->event($v1, self::V1, '2026-11-22 08:05:00', 'screen_view', ['screen' => 'quiz']);  // не лендинг
        $this->event($v1, self::V1, '2026-11-22 08:15:00', 'paywall_view');
        $this->event($v1, self::V1, '2026-11-22 08:15:05', 'paywall_view');  // повтор — всё равно один участник
        $this->event($v1, self::V1, '2026-11-22 08:16:00', 'checkout_view');
        $this->event($bot, self::BOT, '2026-11-22 08:16:00', 'paywall_view');
        foreach ([[$v1, self::V1, 1], [$v1, self::V1, 1], [$v1, self::V1, 2], [$v1, self::V1, 3], [$v2, self::V2, 1], [$v2, self::V2, 2], [$bot, self::BOT, 1]] as $i => [$visit, $visitor, $n]) {
            $this->event($visit, $visitor, sprintf('2026-11-22 08:%02d:00', 10 + $i), 'question_view', ['qid' => "q$n", 'n' => $n]);
        }

        $s1 = $this->session(self::V1, '2026-11-22 08:05:00', 30, finished: true, categories: [1 => 'num']);
        $s2 = $this->session(self::V2, '2026-11-22 09:05:00', 10, categories: [1 => 'num']);
        $s4 = $this->session(self::V4, '2026-11-22 14:30:00', 3, categories: [1 => 'logic', 2 => 'verbal', 3 => 'logic']);
        $s5 = $this->session(self::V5, '2026-11-22 12:00:00', 30, finished: true, categories: [1 => 'num', 3 => 'logic']);
        $s6 = $this->session(null, '2026-11-22 12:30:00', 5, categories: [1 => 'logic', 2 => 'verbal', 3 => 'verbal']);
        $sBot = $this->session(self::BOT, '2026-11-22 08:05:00', 30, finished: true);
        // Вчерашнее прохождение и «завтрашнее» по границе дня — в сегодняшние числа не входят.
        $this->session(self::V1, '2026-11-21 20:59:59', 30, finished: true);
        $this->session(self::V2, '2026-11-22 21:00:00', 2);

        $this->payment($s1, '2026-11-22 08:20:00', 2900);
        $this->payment($s5, '2026-11-22 12:30:00', 2900);
        $this->payment($s5, '2026-11-22 12:31:00', 2900, 'failed');
        $this->payment($s6, '2026-11-22 13:00:00', 39900);
        $this->payment($sBot, '2026-11-22 08:20:00', 2900);

        foreach ([[$s1, 4000], [$s2, 2000], [$s4, 8000], [$s5, 10000], [$s6, 0], [$sBot, 99000]] as [$session, $ms]) {
            $this->timing($session, 1, $ms);
        }
        $this->timing($s1, 2, 3000);
        $this->timing($s2, 3, 5000, 0);  // ответа не было — не замер
    }
}
