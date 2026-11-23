<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

use Iq\Analytics\Geo;
use Iq\Analytics\GeoLocator;
use Iq\Analytics\VisitorCookie;
use Iq\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/** POST /api/collect — docs/analytics.md, §3. */
final class CollectTest extends ApiTestCase
{
    private const string VISITOR = '6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b';
    private const string UA_IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookies = [$this->app->get(VisitorCookie::class)->name() => self::VISITOR];
    }

    /**
     * @param array<string, mixed> $ctx      поверх контекста по умолчанию
     * @param list<array<string, mixed>>|null $events
     * @return array<string, mixed>
     */
    private static function batch(array $ctx = [], ?array $events = null): array
    {
        return [
            'v' => 1,
            'ctx' => $ctx + [
                'path' => '/',
                'ref' => 'https://t.me/some_channel/123?secret=1',
                'utm' => ['source' => 'tg_channel', 'medium' => 'post', 'campaign' => 'launch', 'content' => null, 'term' => null],
                'sw' => 390, 'sh' => 844, 'dpr' => 3, 'tz' => 'Europe/Moscow', 'lang' => 'ru-RU',
                'wd' => false,
                'exp' => ['smoke' => 'a'],
            ],
            'events' => $events ?? [
                ['n' => 'page_view', 't' => 0, 'p' => ['path' => '/']],
                ['n' => 'click', 't' => 5321, 'p' => ['id' => 'start_test']],
            ],
        ];
    }

    /** @param array<string, mixed> $batch */
    private function collect(array $batch, string $ua = self::UA_IPHONE): Response
    {
        $body = json_encode($batch, JSON_THROW_ON_ERROR);
        return $this->rawRequest('POST', '/api/collect', $body, [
            'origin' => 'https://iq.test',
            'content-type' => 'application/json',
            'content-length' => (string) strlen($body),
            'user-agent' => $ua,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function visits(): array
    {
        return $this->db()->all('SELECT * FROM visits ORDER BY id');
    }

    /** @return list<array<string, mixed>> */
    private function events(): array
    {
        return $this->db()->all('SELECT * FROM analytics_events ORDER BY id');
    }

    public function testBatchIsStoredWithAVisitAndAVisitor(): void
    {
        $this->freezeClock();
        $res = $this->collect(self::batch());
        self::assertSame(204, $res->status);
        self::assertSame('', $res->body);

        $visits = $this->visits();
        self::assertCount(1, $visits);
        $v = $visits[0];
        self::assertSame(self::VISITOR, $v['visitor_id']);
        self::assertSame('/', $v['landing_path']);
        self::assertSame('t.me', $v['referrer_host'], 'только хост, без пути и query');
        self::assertSame(['tg_channel', 'post', 'launch', null, null], [$v['utm_source'], $v['utm_medium'], $v['utm_campaign'], $v['utm_content'], $v['utm_term']]);
        self::assertSame(['mobile', 'ios', 'safari', 390, 2], [$v['device'], $v['os'], $v['browser'], $v['screen_w'], $v['events']]);
        self::assertNull($v['country']);
        // Время событий — по часам сервера: последнее событие — момент приёма, первое — на 5321 мс раньше.
        self::assertSame('2026-11-22 11:59:54.679', $v['started_at']);
        self::assertSame('2026-11-22 12:00:00.000', $v['last_at']);

        $events = $this->events();
        self::assertSame(['page_view', 'click'], array_column($events, 'name'));
        self::assertSame(['2026-11-22 11:59:54.679', '2026-11-22 12:00:00.000'], array_column($events, 'at'));
        self::assertSame([$v['id'], $v['id']], array_column($events, 'visit_id'));
        self::assertSame(['path' => '/'], json_decode(self::strAt($events[0], 'props'), true));
        self::assertSame(['id' => 'start_test'], json_decode(self::strAt($events[1], 'props'), true));

        $visitor = $this->db()->one('SELECT * FROM visitors WHERE id = ?', [self::VISITOR]);
        self::assertNotNull($visitor);
        self::assertSame([0, $v['id'], '2026-11-22 11:59:54.679', '2026-11-22 12:00:00.000'], [$visitor['is_bot'], $visitor['first_visit_id'], $visitor['first_seen'], $visitor['last_seen']]);
    }

    public function testNothingIsStoredAboutTheIpOrTheFullUserAgent(): void
    {
        $this->collect(self::batch());
        foreach (['visits', 'visitors', 'analytics_events'] as $table) {
            $dump = json_encode($this->db()->all("SELECT * FROM $table"), JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('203.0.113', $dump, $table);
            self::assertStringNotContainsString('AppleWebKit', $dump, $table);
            self::assertStringNotContainsString('secret', $dump, $table);
        }
    }

    public function testWithoutVisitorCookieNothingIsWritten(): void
    {
        foreach ([[], [$this->app->get(VisitorCookie::class)->name() => 'not-a-uuid']] as $cookies) {
            $this->cookies = $cookies;
            self::assertSame(204, $this->collect(self::batch())->status);
        }
        self::assertSame([], $this->visits());
        self::assertSame([], $this->events());
        self::assertSame(0, $this->countRows('SELECT COUNT(*) AS n FROM visitors'));
    }

    public function testNextBatchWithinThirtyMinutesContinuesTheVisit(): void
    {
        $clock = $this->freezeClock();
        $this->collect(self::batch());
        $clock->advance('+29 minutes');
        // После перехода внутри приложения меток в адресе уже нет: пачка без UTM визит не обрывает.
        $this->collect(self::batch(['utm' => null, 'path' => '/t/x'], [['n' => 'screen_view', 't' => 0, 'p' => ['screen' => 'quiz']]]));

        $visits = $this->visits();
        self::assertCount(1, $visits);
        self::assertSame(3, $visits[0]['events']);
        self::assertSame('2026-11-22 12:29:00.000', $visits[0]['last_at']);
        self::assertSame('/', $visits[0]['landing_path']);
        self::assertCount(3, $this->events());
        $visitor = $this->db()->one('SELECT last_seen FROM visitors WHERE id = ?', [self::VISITOR]);
        self::assertSame(['last_seen' => '2026-11-22 12:29:00.000'], $visitor);
    }

    public function testPauseLongerThanThirtyMinutesStartsANewVisit(): void
    {
        $clock = $this->freezeClock();
        $this->collect(self::batch());
        $clock->advance('+31 minutes');
        $this->collect(self::batch(['utm' => null, 'ref' => null]));

        $visits = $this->visits();
        self::assertCount(2, $visits);
        self::assertNull($visits[1]['utm_source']);
        self::assertNull($visits[1]['referrer_host']);
        self::assertSame(2, $this->countRows('SELECT COUNT(DISTINCT visit_id) AS n FROM analytics_events'));
        $visitor = $this->db()->one('SELECT first_visit_id FROM visitors WHERE id = ?', [self::VISITOR]);
        self::assertSame(['first_visit_id' => $visits[0]['id']], $visitor, 'первый визит не перезаписывается');
    }

    public function testDifferentUtmStartsANewVisit(): void
    {
        $this->freezeClock();
        $this->collect(self::batch());
        $this->collect(self::batch(['utm' => ['source' => 'vk']]));
        self::assertSame(['tg_channel', 'vk'], array_column($this->visits(), 'utm_source'));
    }

    public function testWebdriverMarksTheVisitorAsBotButEventsAreKept(): void
    {
        $this->collect(self::batch());
        $this->collect(self::batch(['wd' => true]));
        $this->collect(self::batch());  // флаг бота не снимается
        self::assertSame(['is_bot' => 1], $this->db()->one('SELECT is_bot FROM visitors'));
        self::assertCount(6, $this->events());
    }

    public function testBotUserAgentMarksTheVisitorAsBot(): void
    {
        $this->collect(self::batch(), 'Mozilla/5.0 (compatible; YandexBot/3.0; +http://yandex.com/bots)');
        self::assertSame(['is_bot' => 1], $this->db()->one('SELECT is_bot FROM visitors'));
    }

    public function testUnknownEventsAreDroppedSilently(): void
    {
        $this->collect(self::batch(events: [
            ['n' => 'page_view', 't' => 0, 'p' => ['path' => '/']],
            ['n' => 'something_new', 't' => 10, 'p' => ['x' => 1]],
        ]));
        self::assertSame(['page_view'], array_column($this->events(), 'name'));
        self::assertSame(1, $this->visits()[0]['events']);
    }

    public function testBatchOfOnlyUnknownEventsWritesNothing(): void
    {
        self::assertSame(204, $this->collect(self::batch(events: [['n' => 'something_new', 't' => 0]]))->status);
        self::assertSame([], $this->visits());
    }

    public function testPropsAreFilteredAndSanitized(): void
    {
        $this->collect(self::batch(events: [
            ['n' => 'page_view', 't' => 0, 'p' => ['path' => '/t/abc?email=a@b.c#x', 'title' => 'не нужен']],
            ['n' => 'js_error', 't' => 1, 'p' => ['msg' => 'TypeError at https://iq.test/assets/a.js?token=123 line 1']],
            ['n' => 'paywall_view', 't' => 2, 'p' => []],
            ['n' => 'question_view', 't' => 3, 'p' => ['qid' => 'q7', 'n' => 7]],
            ['n' => 'scroll_depth', 't' => 4, 'p' => ['pct' => 50]],
        ]));
        $props = array_map(
            static fn (array $e): mixed => $e['props'] === null ? null : json_decode(self::strAt($e, 'props'), true),
            $this->events(),
        );
        self::assertSame([
            ['path' => '/t/abc'],
            ['msg' => 'TypeError at https://iq.test/assets/a.js line 1'],
            null,
            ['n' => 7, 'qid' => 'q7'],
            ['pct' => 50],
        ], $props);
    }

    public function testInternalReferrerIsNotASource(): void
    {
        $this->collect(self::batch(['ref' => 'https://iq.test/t/abc']));
        self::assertNull($this->visits()[0]['referrer_host']);
    }

    public function testLandingPathLosesItsQuery(): void
    {
        $this->collect(self::batch(['path' => '/?utm_source=x&email=a@b.c']));
        self::assertSame('/', $this->visits()[0]['landing_path']);
    }

    public function testGeoComesFromTheLocatorOncePerVisit(): void
    {
        $calls = new \ArrayObject();
        $this->app->instance(GeoLocator::class, new class ($calls) implements GeoLocator {
            /** @param \ArrayObject<int, string> $calls */
            public function __construct(private \ArrayObject $calls)
            {
            }

            public function locate(string $ip): Geo
            {
                $this->calls->append($ip);
                return new Geo('ru', 'Москва');
            }
        });
        $this->collect(self::batch());
        $this->collect(self::batch());
        self::assertSame([self::IP], $calls->getArrayCopy());
        self::assertSame(['RU', 'Москва'], [$this->visits()[0]['country'], $this->visits()[0]['city']]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function invalidBatches(): array
    {
        $ok = self::batch();
        $event = static fn (array $e): array => ['events' => [$e]] + $ok;
        $tooManyProps = [];
        for ($i = 0; $i < 9; $i++) {
            $tooManyProps['k' . str_repeat('a', $i)] = 1;
        }
        return [
            'нет v' => [array_diff_key($ok, ['v' => 1])],
            'v = 2' => [['v' => 2] + $ok],
            'нет ctx' => [array_diff_key($ok, ['ctx' => 1])],
            'ctx — список' => [['ctx' => [1, 2]] + $ok],
            'path не с /' => [self::batch(['path' => 'http://x'])],
            'utm лишний ключ' => [self::batch(['utm' => ['foo' => 'x']])],
            'utm длинный' => [self::batch(['utm' => ['source' => str_repeat('x', 65)]])],
            'sw строка' => [self::batch(['sw' => '390'])],
            'wd строка' => [self::batch(['wd' => 'yes'])],
            'ref число' => [self::batch(['ref' => 5])],
            'exp не строка' => [self::batch(['exp' => ['smoke' => 1]])],
            'нет событий' => [['events' => []] + $ok],
            'events — объект' => [['events' => ['a' => 1]] + $ok],
            '51 событие' => [['events' => array_fill(0, 51, ['n' => 'click', 't' => 0])] + $ok],
            'n не строка' => [$event(['n' => 5, 't' => 0])],
            'n с заглавными' => [$event(['n' => 'Click', 't' => 0])],
            't отрицательный' => [$event(['n' => 'click', 't' => -1])],
            't больше 30 минут' => [$event(['n' => 'click', 't' => 1_800_001])],
            't дробный' => [$event(['n' => 'click', 't' => 1.5])],
            'p — список' => [$event(['n' => 'click', 't' => 0, 'p' => [1]])],
            'p 9 ключей' => [$event(['n' => 'click', 't' => 0, 'p' => $tooManyProps])],
            'p ключ' => [$event(['n' => 'click', 't' => 0, 'p' => ['Id' => 'x']])],
            'p вложенный' => [$event(['n' => 'click', 't' => 0, 'p' => ['id' => ['x']]])],
            'p дробное' => [$event(['n' => 'click', 't' => 0, 'p' => ['x' => 1.5]])],
            'p длинная строка' => [$event(['n' => 'click', 't' => 0, 'p' => ['x' => str_repeat('я', 129)]])],
            'click id' => [$event(['n' => 'click', 't' => 0, 'p' => ['id' => 'Start Test']])],
            'screen не из списка' => [$event(['n' => 'screen_view', 't' => 0, 'p' => ['screen' => 'admin']])],
            'pct 60' => [$event(['n' => 'scroll_depth', 't' => 0, 'p' => ['pct' => 60]])],
            'visibility' => [$event(['n' => 'visibility', 't' => 0, 'p' => ['state' => 'gone']])],
        ];
    }

    /** @param array<string, mixed> $batch */
    #[DataProvider('invalidBatches')]
    public function testInvalidBatchIs422AndNothingIsWritten(array $batch): void
    {
        $this->assertError($this->collect($batch), 422, 'Некорректные события');
        self::assertSame([], $this->events());
    }

    public function testMalformedJsonIs422WithTheSameText(): void
    {
        foreach (['{', '[]', '"x"', ''] as $body) {
            $res = $this->rawRequest('POST', '/api/collect', $body, ['origin' => 'https://iq.test', 'content-length' => (string) strlen($body)]);
            $this->assertError($res, 422, 'Некорректные события');
        }
    }

    public function testFiftyEventsFitAndTheBodyLimitIsSixteenKilobytes(): void
    {
        $events = [];
        for ($i = 0; $i < 50; $i++) {
            $events[] = ['n' => 'js_error', 't' => $i, 'p' => ['msg' => str_repeat('x', 128)]];
        }
        $batch = self::batch(events: $events);
        self::assertGreaterThan(4096, strlen(json_encode($batch, JSON_THROW_ON_ERROR)));
        self::assertSame(204, $this->collect($batch)->status);
        self::assertCount(50, $this->events());

        $huge = self::batch(['tz' => null, 'pad' => str_repeat('x', 16384)]);
        $this->assertError($this->collect($huge), 413, 'Слишком большой запрос');
    }

    public function testForeignOriginIsRejected(): void
    {
        $body = json_encode(self::batch(), JSON_THROW_ON_ERROR);
        $res = $this->rawRequest('POST', '/api/collect', $body, ['origin' => 'https://evil.test', 'content-length' => (string) strlen($body)]);
        self::assertSame(403, $res->status);
    }

    public function testRateLimitIsThirtyBatchesPerMinute(): void
    {
        $this->freezeClock();
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(204, $this->collect(self::batch())->status, "пачка $i");
        }
        $res = $this->collect(self::batch());
        self::assertSame(429, $res->status);
    }

    public function testBoundedNumberOfQueriesPerBatch(): void
    {
        $this->collect(self::batch());  // визит уже есть: худший по числу запросов случай — продление
        $events = array_fill(0, 50, ['n' => 'click', 't' => 0, 'p' => ['id' => 'x']]);
        $before = $this->queries();
        $this->collect(self::batch(events: $events));
        // +1 сам SHOW STATUS; лимит частоты — 1 запрос; приём — 4 (визит, продление, события, посетитель).
        self::assertSame(1 + 1 + 4, $this->queries() - $before);
    }

    private function queries(): int
    {
        // Все запросы приложения — подготовленные: их счётчик и есть число обращений к БД в этом соединении.
        $row = $this->db()->one("SHOW SESSION STATUS LIKE 'Com_stmt_execute'");
        self::assertNotNull($row);
        $value = $row['Value'] ?? null;
        self::assertIsString($value);
        return (int) $value;
    }
}
