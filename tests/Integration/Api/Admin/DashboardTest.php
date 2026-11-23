<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api\Admin;

use Iq\Tests\Integration\Summary\SummaryFixture;

/** Отчёты админки (4.8): числа выводятся вручную из SummaryFixture (сводки за 21 и 22 ноября). */
final class DashboardTest extends DashboardTestCase
{
    private const array ENDPOINTS = ['summary', 'sources', 'experiments', 'questions', 'recent', 'visitor/' . SummaryFixture::V1];

    public function testEveryEndpointNeedsAnAdminSession(): void
    {
        $this->cookies = [];
        foreach (self::ENDPOINTS as $path) {
            $this->assertError($this->get("/api/admin/$path"), 401, 'Нужен вход');
        }
    }

    public function testSummaryTotalsStepsAndDaysForTheDefaultWeek(): void
    {
        $s = $this->ok('/api/admin/summary');
        self::assertSame(['2026-11-16', '2026-11-22'], [$s['from'], $s['to']], 'по умолчанию — 7 дней по сегодня (Москва)');
        self::assertSame(
            ['visitors' => 6, 'landing' => 4, 'quiz_start' => 6, 'q5' => 5, 'q15' => 3, 'q30_answered' => 3, 'quiz_finish' => 3, 'paywall_view' => 1, 'checkout_view' => 1, 'paid' => 3, 'visits' => 7, 'revenue_kopecks' => 45700, 'revenue_per_visitor_kopecks' => 7617],
            $s['totals'],
        );
        $steps = [];
        foreach (self::listAt($s, 'steps') as $step) {
            $steps[self::strAt($step, 'key')] = [$step['count'], $step['pct_of_previous'], $step['pct_of_visitors']];
        }
        self::assertSame([6, null, null], $steps['visitors']);
        self::assertSame([4, 66.7, 66.7], $steps['landing']);
        self::assertSame([6, 150.0, 100.0], $steps['quiz_start'], 'прохождения без лендинга (deep link, без cookie) дают больше 100 %: цифры не прячутся');
        self::assertSame([5, 83.3, 83.3], $steps['q5']);
        self::assertSame([3, 100.0, 50.0], $steps['quiz_finish']);
        self::assertSame([1, 33.3, 16.7], $steps['paywall_view']);
        self::assertSame([3, 300.0, 50.0], $steps['paid']);

        $days = self::listAt($s, 'days');
        self::assertCount(7, $days);
        self::assertSame('2026-11-16', $days[0]['day']);
        self::assertSame(0, $days[0]['visitors']);
        self::assertSame(['2026-11-21', 1, 1, 0], [$days[5]['day'], $days[5]['visitors'], $days[5]['quiz_start'], $days[5]['revenue_kopecks']]);
        self::assertSame(['2026-11-22', 5, 5, 45700], [$days[6]['day'], $days[6]['visitors'], $days[6]['quiz_start'], $days[6]['revenue_kopecks']]);
        self::assertSame(['tg', 'direct', 't.me', 'unknown'], $s['sources']);
        self::assertSame(['smoke:a', 'smoke:b'], $s['experiments']);
        self::assertSame('2026-11-22T15:00:00+00:00', $s['updated_at']);
    }

    public function testSummaryFiltersBySourceAndExperimentVariant(): void
    {
        $tg = $this->ok('/api/admin/summary', ['from' => '2026-11-22', 'to' => '2026-11-22', 'source' => 'TG']);
        self::assertSame(['visitors' => 2, 'landing' => 2, 'quiz_start' => 3, 'q5' => 3, 'q15' => 2, 'q30_answered' => 2, 'quiz_finish' => 2, 'paywall_view' => 1, 'checkout_view' => 1, 'paid' => 2, 'visits' => 2, 'revenue_kopecks' => 5800, 'revenue_per_visitor_kopecks' => 2900], $tg['totals']);
        self::assertSame('tg', $tg['source']);

        $b = $this->ok('/api/admin/summary', ['from' => '2026-11-22', 'to' => '2026-11-22', 'experiment' => 'smoke:b']);
        self::assertSame(2, self::arrAt($b, 'totals')['visitors']);
        self::assertSame(2, self::arrAt($b, 'totals')['quiz_start']);
        self::assertSame('smoke:b', $b['experiment']);

        $both = $this->ok('/api/admin/summary', ['from' => '2026-11-22', 'to' => '2026-11-22', 'experiment' => 'smoke:a', 'source' => 'tg']);
        self::assertSame([1, 2, 5800], [self::arrAt($both, 'totals')['visitors'], self::arrAt($both, 'totals')['quiz_start'], self::arrAt($both, 'totals')['revenue_kopecks']]);
    }

    public function testSummaryOfAPeriodWithoutDataIsAllZerosAndNullRates(): void
    {
        $s = $this->ok('/api/admin/summary', ['from' => '2026-01-01', 'to' => '2026-01-03']);
        self::assertSame(0, self::arrAt($s, 'totals')['visitors']);
        self::assertNull(self::arrAt($s, 'totals')['revenue_per_visitor_kopecks']);
        self::assertCount(3, self::listAt($s, 'days'));
        self::assertNull(self::listAt($s, 'steps')[1]['pct_of_previous']);
    }

    public function testSummaryParamsAreValidated(): void
    {
        $cases = [
            [['from' => '22.11.2026'], 'Параметр from — дата вида ГГГГ-ММ-ДД'],
            [['to' => '2026-02-30'], 'Параметр to — несуществующая дата'],
            [['from' => '2026-11-22', 'to' => '2026-11-21'], 'Начало периода позже конца'],
            [['from' => '2026-05-01', 'to' => '2026-11-22'], 'Период — не больше 180 дней'],
            [['experiment' => 'smoke'], 'Эксперимент — вида ключ:вариант'],
            [['experiment' => 'Smoke:a'], 'Эксперимент — вида ключ:вариант'],
            [['source' => str_repeat('x', 65)], 'Источник — до 64 символов'],
        ];
        foreach ($cases as [$query, $detail]) {
            $this->assertError($this->get('/api/admin/summary', $query), 422, $detail);
        }
        foreach (['sources', 'experiments', 'questions'] as $path) {
            $this->assertError($this->get("/api/admin/$path", ['from' => 'x']), 422, 'Параметр from — дата вида ГГГГ-ММ-ДД');
        }
        // Ровно 180 дней — допустимо, 181 — нет.
        self::assertSame(200, $this->get('/api/admin/summary', ['from' => '2026-05-27', 'to' => '2026-11-22'])->status);
        $this->assertError($this->get('/api/admin/summary', ['from' => '2026-05-26', 'to' => '2026-11-22']), 422, 'Период — не больше 180 дней');
    }

    public function testSourcesTable(): void
    {
        $rows = self::listAt($this->ok('/api/admin/sources'), 'sources');
        self::assertSame(['tg', 'direct', 't.me', 'unknown'], array_column($rows, 'source'), 'по убыванию посетителей');
        [$tg, $direct, $tme, $unknown] = $rows;
        self::assertSame([3, 3, 100.0, 2, 66.7, 2, 66.7, 5800, 1933], [$tg['visitors'], $tg['quiz_start'], $tg['quiz_start_pct'], $tg['quiz_finish'], $tg['quiz_finish_pct'], $tg['paid'], $tg['paid_pct'], $tg['revenue_kopecks'], $tg['revenue_per_visitor_kopecks']]);
        self::assertSame([2, 1, 50.0, 0, 0.0, 0, 0], [$direct['visitors'], $direct['quiz_start'], $direct['quiz_start_pct'], $direct['quiz_finish'], $direct['quiz_finish_pct'], $direct['paid'], $direct['revenue_kopecks']]);
        self::assertSame([1, 0, 0.0, 0], [$tme['visitors'], $tme['quiz_start'], $tme['quiz_start_pct'], $tme['revenue_per_visitor_kopecks']]);
        // Прохождения без cookie: посетителей нет — долей и выручки на посетителя нет, а деньги на месте.
        self::assertSame([0, 2, null, 1, null, 1, 39900, null], [$unknown['visitors'], $unknown['quiz_start'], $unknown['quiz_start_pct'], $unknown['quiz_finish'], $unknown['quiz_finish_pct'], $unknown['paid'], $unknown['revenue_kopecks'], $unknown['revenue_per_visitor_kopecks']]);
    }

    public function testExperimentsReportVariantsAgainstControlWithPlainVerdicts(): void
    {
        $data = $this->ok('/api/admin/experiments');
        self::assertSame(100, $data['min_visitors']);
        $experiments = self::listAt($data, 'experiments');
        self::assertCount(1, $experiments);
        self::assertSame(['smoke', true, 'a'], [$experiments[0]['key'], $experiments[0]['active'], $experiments[0]['control']]);
        [$a, $b] = self::listAt($experiments[0], 'variants');
        self::assertSame(['a', true, 3, 5800], [$a['variant'], $a['control'], $a['visitors'], $a['revenue_kopecks']]);
        self::assertSame(['b', false, 2, 0], [$b['variant'], $b['control'], $b['visitors'], $b['revenue_kopecks']]);

        $metrics = self::arrAt($a, 'metrics');
        self::assertSame([3, 100.0], [self::arrAt($metrics, 'quiz_start')['count'], self::arrAt($metrics, 'quiz_start')['rate_pct']]);
        self::assertNull(self::arrAt($metrics, 'paid')['verdict'], 'у контроля сравнивать не с чем');

        $bm = self::arrAt($b, 'metrics');
        self::assertSame([2, 100.0], [self::arrAt($bm, 'quiz_start')['count'], self::arrAt($bm, 'quiz_start')['rate_pct']]);
        self::assertNull(self::arrAt($bm, 'quiz_start')['p_value'], 'доли 100 % в обоих — тест не определён');
        self::assertEqualsWithDelta(0.136, self::arrAt($bm, 'paid')['p_value'], 0.001);
        $verdict = self::arrAt(self::arrAt($bm, 'paid'), 'verdict');
        self::assertSame('low_data', $verdict['code']);
        self::assertStringStartsWith('Данных мало', self::strAt($verdict, 'text'));
    }

    public function testQuestionsByPosition(): void
    {
        $data = $this->ok('/api/admin/questions');
        $p = self::listAt($data, 'positions');
        self::assertCount(30, $p);
        self::assertSame(range(1, 30), array_column($p, 'position'));
        // 1-я: смотрели V1 и V2; ответили 5 (22.11) + 1 (21.11); время 4 замера — медиана 4000, p75 8000.
        self::assertSame([2, 6, 0, 6, 0.0, 4, 4000, 8000, 'num', 'Числовые закономерности'], [$p[0]['views'], $p[0]['answered'], $p[0]['dropoffs'], $p[0]['reached'], $p[0]['dropoff_pct'], $p[0]['timed'], $p[0]['median_ms'], $p[0]['p75_ms'], $p[0]['category'], $p[0]['category_title']]);
        // 6-я: ответили 3 + 1, отвалился S6 → дошли 5, отвал 20 %. 11-я: ответили 2 + 1, отвалился S2 → дошли 4, отвал 25 %.
        self::assertSame([4, 1, 5, 20.0], [$p[5]['answered'], $p[5]['dropoffs'], $p[5]['reached'], $p[5]['dropoff_pct']]);
        self::assertSame([3, 1, 4, 25.0], [$p[10]['answered'], $p[10]['dropoffs'], $p[10]['reached'], $p[10]['dropoff_pct']]);
        self::assertSame([3, 0, 3, 0.0, null, null], [$p[29]['answered'], $p[29]['dropoffs'], $p[29]['reached'], $p[29]['dropoff_pct'], $p[29]['median_ms'], $p[29]['p75_ms']]);
        // Категория 3-й позиции: ничья logic / pattern между днями → по алфавиту.
        self::assertSame('logic', $p[2]['category']);
        // На 22.11 отдельно: только дневные числа.
        $day = self::listAt($this->ok('/api/admin/questions', ['from' => '2026-11-22', 'to' => '2026-11-22']), 'positions');
        self::assertSame([5, 5], [$day[0]['answered'], $day[1]['answered']]);
    }

    public function testRecentVisitsShowSourceGeoDeviceAndFurthestStep(): void
    {
        $visits = self::listAt($this->ok('/api/admin/recent'), 'visits');
        self::assertCount(8, $visits, 'бот не показывается');
        self::assertSame(
            [SummaryFixture::V7, SummaryFixture::V3, SummaryFixture::V4, SummaryFixture::V3, SummaryFixture::V2, SummaryFixture::V1, SummaryFixture::V6, SummaryFixture::V5],
            array_column($visits, 'visitor_id'),
            'свежие первыми',
        );
        self::assertSame(['visit', 'visit', 'landing', 'landing', 'landing', 'paid', 'visit', 'visit'], array_column($visits, 'step'));
        self::assertSame(['tg', 'RU', 'Москва', 'mobile', 'android', 'chrome', '2026-11-22T08:00:00+00:00'], [$visits[5]['source'], $visits[5]['country'], $visits[5]['city'], $visits[5]['device'], $visits[5]['os'], $visits[5]['browser'], $visits[5]['started_at']]);
        self::assertSame(['t.me', 'direct', 'tg'], [$visits[1]['source'], $visits[2]['source'], $visits[4]['source']]);
        self::assertSame('desktop', $visits[4]['device']);
        self::assertArrayNotHasKey('ip', $visits[0]);
    }

    public function testRecentIsLimitedToFiftyVisits(): void
    {
        $fx = new SummaryFixture($this->db());
        for ($i = 0; $i < 60; $i++) {
            $id = sprintf('00000000-0000-4000-8000-%012d', 500 + $i);
            $fx->visitor($id);
            $fx->visit($id, '2026-11-22 12:00:00');
        }
        self::assertCount(50, self::listAt($this->ok('/api/admin/recent'), 'visits'));
    }

    public function testVisitorTimeline(): void
    {
        $v = $this->ok('/api/admin/visitor/' . SummaryFixture::V1);
        self::assertSame([SummaryFixture::V1, false, [['experiment' => 'smoke', 'variant' => 'a']]], [$v['id'], $v['is_bot'], $v['experiments']]);
        $visits = self::listAt($v, 'visits');
        self::assertCount(1, $visits);
        self::assertSame(['tg', 'Москва', 'mobile'], [$visits[0]['source'], $visits[0]['city'], $visits[0]['device']]);
        $events = self::listAt($v, 'events');
        self::assertSame(['screen_view', 'screen_view', 'question_view', 'question_view', 'question_view', 'question_view', 'paywall_view', 'paywall_view', 'checkout_view'], array_column($events, 'name'), 'по возрастанию времени');
        self::assertSame(['screen' => 'landing'], $events[0]['props']);
        self::assertEqualsCanonicalizing(['qid' => 'q1', 'n' => 1], $events[2]['props']);  // MySQL хранит JSON с ключами в своём порядке
        self::assertNull($events[6]['props']);
        $sessions = self::listAt($v, 'sessions');
        self::assertSame([['finished', 30], ['finished', 30]], array_map(static fn (array $s): array => [$s['status'], $s['answered']], $sessions));
        self::assertSame('2026-11-22T08:05:00+00:00', $sessions[0]['created_at']);
        $payments = self::listAt($v, 'payments');
        self::assertCount(1, $payments);
        self::assertSame([2900, 'succeeded', 'RUB'], [$payments[0]['amount_kopecks'], $payments[0]['status'], $payments[0]['currency']]);
        self::assertStringNotContainsString('email', json_encode($v, JSON_THROW_ON_ERROR), 'личные данные клиента не выдаются');
    }

    public function testVisitorTimelineOfABotIsFlaggedAndUnknownVisitorsAre404(): void
    {
        self::assertTrue($this->ok('/api/admin/visitor/' . SummaryFixture::BOT)['is_bot']);
        $this->assertError($this->get('/api/admin/visitor/00000000-0000-4000-8000-00000000ffff'), 404, 'Посетитель не найден');
        $this->assertError($this->get('/api/admin/visitor/not-a-uuid'), 404, 'Посетитель не найден');
        $this->assertError($this->get('/api/admin/visitor/' . rawurlencode("x' OR 1=1 --")), 404, 'Посетитель не найден');
    }

    public function testResponsesAreNotCacheableAndNotIndexable(): void
    {
        $res = $this->get('/api/admin/summary');
        self::assertSame('no-store', self::header($res, 'Cache-Control'));
        self::assertSame('noindex', self::header($res, 'X-Robots-Tag'));
    }
}
