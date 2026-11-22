<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Scoring;

use DateTimeImmutable;
use Iq\Container;
use Iq\Infra\Database;
use Iq\Infra\Time;
use Iq\Scoring\CalibrationJob;
use Iq\Scoring\CalibrationRepository;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

final class CalibrationJobTest extends TestCase
{
    private Container $app;
    private Database $db;

    protected function setUp(): void
    {
        $this->app = TestApp::boot();
        $this->db = $this->app->get(Database::class);
    }

    /** Одно задание на сессию: тип k:3:a, 5 вариантов, верный ответ 0. */
    private function insertSession(int $n, bool $correct, int $seconds, string $status = 'finished', ?int $profile = null, string $createdAt = '2026-01-01 10:00:00'): void
    {
        $created = new DateTimeImmutable($createdAt, new \DateTimeZone('UTC'));
        $questions = [['id' => 'q1', 'cat' => 'num', 'difficulty' => 3, 'kind' => 'k:3:a', 'correct' => 0, 'options' => ['1', '2', '3', '4', '5']]];
        $this->db->run(
            'INSERT INTO test_sessions (id, profile_id, created_at, finished_at, status, questions, answers) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                sprintf('%036d', $n),
                sprintf('%036d', 1000 + ($profile ?? $n)),
                Time::toDb($created),
                Time::toDb($created->modify("+$seconds seconds")),
                $status,
                json_encode($questions, JSON_THROW_ON_ERROR),
                json_encode(['q1' => $correct ? 0 : 1], JSON_THROW_ON_ERROR),
            ],
        );
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT kind, difficulty, responses, pass_rate, updated_at FROM calibrations') as $row) {
            $out[is_string($row['kind']) ? $row['kind'] : ''] = $row;
        }
        return $out;
    }

    public function testRunCalibratesHonestSessionsAndSkipsFastOnes(): void
    {
        // 40 честных (30 верных), 20 быстрых «кликов наугад» (все неверные), 5 неоконченных.
        for ($i = 1; $i <= 40; $i++) {
            $this->insertSession($i, $i <= 30, 600);
        }
        for ($i = 41; $i <= 60; $i++) {
            $this->insertSession($i, false, 30);
        }
        for ($i = 61; $i <= 65; $i++) {
            $this->insertSession($i, true, 600, 'started');
        }

        $summary = $this->app->get(CalibrationJob::class)->run(120);

        self::assertSame(60, $summary['finished']);
        self::assertSame(40, $summary['counted']);
        self::assertSame(1, $summary['calibrated']);
        $rows = $this->rows();
        self::assertSame(['k:3:a'], array_keys($rows));
        self::assertSame(40, $rows['k:3:a']['responses']);
        self::assertSame(0.75, $rows['k:3:a']['pass_rate']);
        self::assertSame(
            $summary['types']['k:3:a']['difficulty'],
            $rows['k:3:a']['difficulty'],
        );
        // Решили 75% при угадывании 20% — задание легче экспертной сложности 0.
        self::assertLessThan(0.0, $rows['k:3:a']['difficulty']);
        self::assertSame(['k:3:a' => $rows['k:3:a']['difficulty']], $this->app->get(CalibrationRepository::class)->loadDifficulties());
    }

    /** Скрипт из одного браузера (один профиль) не должен сдвигать сложность: считается одно, первое прохождение. */
    public function testOnlyTheFirstFinishedSessionOfAProfileCounts(): void
    {
        // Профиль 1: первое прохождение (по времени завершения) — верное; его id при этом больше, чем у остальных.
        $this->insertSession(900, true, 600, profile: 1, createdAt: '2026-01-01 10:00:00');
        for ($i = 1; $i <= 50; $i++) {
            $this->insertSession($i, false, 600, profile: 1, createdAt: '2026-01-02 10:00:00');
        }
        // Незаконченное прохождение раньше не считается «первым законченным».
        $this->insertSession(800, false, 600, 'started', profile: 2, createdAt: '2025-12-01 10:00:00');
        $this->insertSession(801, true, 600, profile: 2, createdAt: '2026-01-03 10:00:00');
        // Профиль 3 — ничья по времени завершения: берём меньший id, ровно одно.
        $this->insertSession(701, true, 600, profile: 3);
        $this->insertSession(702, false, 600, profile: 3);

        // 30 других профилей по одному прохождению (20 верных): набирают минимум данных для калибровки.
        for ($i = 200; $i < 230; $i++) {
            $this->insertSession($i, $i < 220, 600);
        }

        $summary = $this->app->get(CalibrationJob::class)->run(120);

        self::assertSame(33, $summary['finished']);
        self::assertSame(33, $summary['counted']);
        self::assertSame(33, $this->rows()['k:3:a']['responses']);
        self::assertEqualsWithDelta(23 / 33, $this->rows()['k:3:a']['pass_rate'], 1e-3);
    }

    public function testSecondRunUpdatesRowsInsteadOfFailing(): void
    {
        for ($i = 1; $i <= 40; $i++) {
            $this->insertSession($i, $i <= 30, 600);
        }
        $job = $this->app->get(CalibrationJob::class);
        $job->run(120);
        $first = $this->rows()['k:3:a'];

        for ($i = 41; $i <= 80; $i++) {
            $this->insertSession($i, false, 600);
        }
        $job->run(120);
        $rows = $this->rows();

        self::assertCount(1, $rows);
        self::assertSame(80, $rows['k:3:a']['responses']);
        self::assertSame(0.375, $rows['k:3:a']['pass_rate']);
        self::assertGreaterThan($first['difficulty'], $rows['k:3:a']['difficulty']);
    }

    public function testMinSecondsIsConfigurable(): void
    {
        for ($i = 1; $i <= 35; $i++) {
            $this->insertSession($i, true, 30);
        }
        self::assertSame(0, $this->app->get(CalibrationJob::class)->run(120)['counted']);
        self::assertSame([], $this->rows());
        self::assertSame(35, $this->app->get(CalibrationJob::class)->run(0)['counted']);
        self::assertCount(1, $this->rows());
    }

    public function testRepositorySavesWithGivenTime(): void
    {
        $repo = $this->app->get(CalibrationRepository::class);
        $now = new DateTimeImmutable('2026-05-05 12:00:00.123', new \DateTimeZone('UTC'));
        $repo->save(['a:1:x' => ['difficulty' => 0.5, 'responses' => 31, 'pass_rate' => 0.4, 'prior' => -2.0]], $now);
        $repo->save(['a:1:x' => ['difficulty' => 0.6, 'responses' => 32, 'pass_rate' => 0.41, 'prior' => -2.0]], $now->modify('+1 day'));

        $rows = $this->rows();
        self::assertSame(0.6, $rows['a:1:x']['difficulty']);
        self::assertSame(32, $rows['a:1:x']['responses']);
        self::assertSame('2026-05-06 12:00:00.123', $rows['a:1:x']['updated_at']);
        self::assertSame(['a:1:x' => 0.6], $repo->loadDifficulties());
    }
}
