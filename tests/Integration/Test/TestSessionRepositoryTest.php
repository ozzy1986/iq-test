<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Test;

use Iq\Analytics\EventLog;
use Iq\Container;
use Iq\Infra\Database;
use Iq\Infra\Uuid;
use Iq\Test\Generator;
use Iq\Http\HttpError;
use Iq\Http\Request;
use Iq\Identity\Identity;
use Iq\Test\SessionLookup;
use Iq\Test\SessionStatus;
use Iq\Test\SessionView;
use Iq\Test\TestSession;
use Iq\Test\TestSessionRepository;
use PHPUnit\Framework\TestCase;
use Iq\Tests\TestApp;

final class TestSessionRepositoryTest extends TestCase
{
    private Container $app;
    private TestSessionRepository $repo;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->repo = $this->app->get(TestSessionRepository::class);
    }

    private function started(string $profile, string $at = '2026-11-22 18:00:00.250'): TestSession
    {
        $s = new TestSession(
            id: Uuid::v4(),
            profileId: $profile,
            createdAt: new \DateTimeImmutable($at, new \DateTimeZone('UTC')),
            status: SessionStatus::Started,
            questions: Generator::build(42),
            answers: [],
        );
        $this->repo->insert($s);
        return $s;
    }

    public function testRoundTripKeepsQuestionsExactlyAndAnswersAsObject(): void
    {
        $s = $this->started(Uuid::v4());
        $loaded = $this->repo->find($s->id);

        self::assertNotNull($loaded);
        self::assertEquals($s->questions, $loaded->questions); // MySQL JSON сортирует ключи объектов — порядок ключей не гарантирован
        self::assertSame([], $loaded->answers);
        self::assertSame(SessionStatus::Started, $loaded->status);
        self::assertEquals($s->createdAt, $loaded->createdAt);
        self::assertNull($this->repo->find(Uuid::v4()));

        $raw = $this->app->get(Database::class)->one('SELECT answers FROM test_sessions WHERE id = ?', [$s->id]);
        self::assertSame('{}', $raw['answers'] ?? null);
    }

    public function testAnswersFinishAndEmails(): void
    {
        $s = $this->started(Uuid::v4());
        $this->repo->saveAnswers($s->id, ['q1' => 2, 'q10' => 0]);
        $at = new \DateTimeImmutable('2026-11-22 18:12:30.900', new \DateTimeZone('UTC'));
        $this->repo->markFinished($s->id, $at, 21, 118, 6, 88, ['pattern' => ['correct' => 5, 'total' => 8]]);
        // Повторное завершение ничего не меняет.
        $this->repo->markFinished($s->id, $at->modify('+1 hour'), 1, 70, 9, 2, []);
        $this->repo->setEmail($s->id, 'a@b.ru');
        $this->repo->setLeadEmail($s->id, 'lead@b.ru');

        $f = $this->repo->find($s->id, forUpdate: false);
        self::assertNotNull($f);
        self::assertTrue($f->isFinished());
        self::assertEquals(['q1' => 2, 'q10' => 0], $f->answers);
        self::assertSame([21, 118, 6, 88], [$f->correct, $f->iq, $f->iqMargin, $f->percentile]);
        self::assertEquals(['pattern' => ['correct' => 5, 'total' => 8]], $f->breakdown);
        self::assertSame(750, $f->durationSec());
        self::assertSame(['a@b.ru', 'lead@b.ru'], [$f->email, $f->leadEmail]);
    }

    public function testFinishedByProfileIsOrderedAndScoped(): void
    {
        $p = Uuid::v4();
        $b = $this->started($p, '2026-11-20 10:00:00');
        $a = $this->started($p, '2026-11-19 10:00:00');
        $this->started($p); // не завершено
        $this->started(Uuid::v4()); // чужое
        $this->repo->markFinished($b->id, new \DateTimeImmutable('2026-11-20 10:10:00', new \DateTimeZone('UTC')), 1, 120, 5, 90, []);
        $this->repo->markFinished($a->id, new \DateTimeImmutable('2026-11-19 10:10:00', new \DateTimeZone('UTC')), 1, 100, 5, 50, []);

        $rows = $this->repo->finishedByProfile($p);
        self::assertSame([$a->id, $b->id], array_column($rows, 'id'));
        self::assertSame([100, 120], array_column($rows, 'iq'));
    }

    public function testEventLogWritesFunnelStep(): void
    {
        $s = $this->started(Uuid::v4());
        $this->app->get(EventLog::class)->track('test_start', $s->id);
        $row = $this->app->get(Database::class)->one('SELECT name, session_id FROM events WHERE session_id = ?', [$s->id]);
        self::assertSame(['name' => 'test_start', 'session_id' => $s->id], $row);
    }

    public function testViewNeverLeaksAnswersKeyOrResult(): void
    {
        $s = $this->started(Uuid::v4());
        $view = $this->app->get(SessionView::class);

        $json = json_encode($view->state($s, null), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"answers":{}', $json);
        self::assertStringNotContainsString('"correct"', $json);
        self::assertStringNotContainsString('"explain"', $json);
        self::assertStringNotContainsString('preview', $json);

        $breakdown = [
            'pattern' => ['correct' => 8, 'total' => 12], 'num' => ['correct' => 6, 'total' => 8],
            'logic' => ['correct' => 4, 'total' => 5], 'verbal' => ['correct' => 2, 'total' => 5],
        ];
        $this->repo->markFinished($s->id, new \DateTimeImmutable('2026-11-22 18:05:00.250', new \DateTimeZone('UTC')), 20, 130, 5, 97, $breakdown);
        $finished = $this->repo->find($s->id);
        self::assertNotNull($finished);
        $state = $view->state($finished, null);
        self::assertSame([
            'duration_sec' => 300, 'answered' => 0, 'total' => 30,
            'categories' => ['Визуальные паттерны', 'Числовые закономерности', 'Логические выводы', 'Вербальная логика'],
            'iq' => 130, 'margin' => 5, 'percentile' => 97,
            'level' => ['title' => 'Очень высокий', 'text' => 'Вы справились почти со всеми заданиями, включая самые сложные. '
                . 'Такой результат показывает около 2% людей.'],
            'teaser' => ['key' => 'logic', 'title' => 'Логические выводы', 'correct' => 4, 'total' => 5],
        ], $state['preview'] ?? null);
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('"breakdown"', $json);
        self::assertStringNotContainsString('"pattern"', $json);
        self::assertFalse($state['access']);
    }

    public function testLookupGivesTheSameNotFoundForMalformedMissingAndForeign(): void
    {
        $lookup = $this->app->get(SessionLookup::class);
        $owner = new Identity(Uuid::v4());
        $s = $this->started($owner->profileId);
        $request = static fn (string $id, ?Identity $who): Request => (new Request('GET', "/api/sessions/$id", attributes: $who === null ? [] : [Identity::class => $who]))
            ->withParams(['id' => $id]);

        self::assertSame($s->id, $lookup->forRequest($request($s->id, $owner))->id);
        self::assertTrue($lookup->owns($request($s->id, $owner), $s->id));
        $cases = [
            ['nope', $owner], [Uuid::v4(), $owner], [strtoupper($s->id), $owner],
            [$s->id, new Identity(Uuid::v4())],  // чужой профиль
            [$s->id, null],                       // нет cookie
        ];
        foreach ($cases as [$id, $who]) {
            self::assertFalse($lookup->owns($request($id, $who), $id));
            try {
                $lookup->forRequest($request($id, $who));
                self::fail("ожидался 404 для $id");
            } catch (HttpError $e) {
                self::assertSame([404, 'Тест не найден'], [$e->status, $e->detail]);
            }
        }
    }
}
