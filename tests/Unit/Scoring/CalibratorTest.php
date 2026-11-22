<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Scoring;

use Iq\Scoring\Calibrator;
use Iq\Scoring\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CalibratorTest extends TestCase
{
    private const float EPS = 1e-9;

    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/calibration.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testConstantsMatchFixture(): void
    {
        /** @var array<string, int|float> $k */
        $k = self::fixture()['constants'];
        self::assertSame($k['min_responses'], Calibrator::MIN_RESPONSES);
        self::assertSame($k['prior_weight'], Calibrator::PRIOR_WEIGHT);
        self::assertSame($k['min_seconds'], Calibrator::MIN_SECONDS);
        self::assertSame((float) $k['limit'], Calibrator::LIMIT);
    }

    /** @return iterable<string, array{float, float, float}> */
    public static function passRates(): iterable
    {
        /** @var list<array{b: float, guess: float, rate: float}> $rows */
        $rows = self::fixture()['expected_pass_rate'];
        foreach ($rows as $i => $r) {
            yield "#$i" => [(float) $r['b'], (float) $r['guess'], (float) $r['rate']];
        }
    }

    #[DataProvider('passRates')]
    public function testExpectedPassRate(float $b, float $guess, float $rate): void
    {
        self::assertEqualsWithDelta($rate, Calibrator::expectedPassRate($b, $guess), self::EPS);
    }

    /** @return iterable<string, array{float, float, float}> */
    public static function difficulties(): iterable
    {
        /** @var list<array{rate: float, guess: float, b: float}> $rows */
        $rows = self::fixture()['difficulty_from_pass_rate'];
        foreach ($rows as $i => $r) {
            yield "#$i" => [(float) $r['rate'], (float) $r['guess'], (float) $r['b']];
        }
    }

    #[DataProvider('difficulties')]
    public function testDifficultyFromPassRate(float $rate, float $guess, float $b): void
    {
        self::assertEqualsWithDelta($b, Calibrator::difficultyFromPassRate($rate, $guess), self::EPS);
    }

    public function testCollectMatchesFixture(): void
    {
        $f = self::fixture();
        /** @var list<array{questions: list<array<string, mixed>>, answers: array<string, int>}> $sessions */
        $sessions = $f['sessions'];
        $pairs = array_map(static fn (array $s): array => [$s['questions'], $s['answers']], $sessions);
        /** @var array<string, array{total: int, correct: int, guess: float, prior: float}> $expected */
        $expected = $f['stats'];

        $stats = Calibrator::collect($pairs);

        self::assertSame(array_keys($expected), array_keys($stats));
        foreach ($expected as $kind => $row) {
            self::assertSame($row['total'], $stats[$kind]['total'], $kind);
            self::assertSame($row['correct'], $stats[$kind]['correct'], $kind);
            self::assertEqualsWithDelta($row['guess'], $stats[$kind]['guess'], self::EPS, $kind);
            self::assertEqualsWithDelta($row['prior'], $stats[$kind]['prior'], self::EPS, $kind);
        }
    }

    public function testCalibrateMatchesFixture(): void
    {
        $f = self::fixture();
        /** @var array<string, array{total: int, correct: int, guess: float, prior: float}> $stats */
        $stats = $f['stats'];
        /** @var array<string, array{difficulty: float, responses: int, pass_rate: float, prior: float}> $expected */
        $expected = $f['calibrated'];

        $got = Calibrator::calibrate($stats);

        self::assertSame(array_keys($expected), array_keys($got));
        foreach ($expected as $kind => $row) {
            // Округление до 3 и 4 знаков — банковское, как в Python; сравниваем точно.
            self::assertSame((float) $row['difficulty'], $got[$kind]['difficulty'], $kind);
            self::assertSame($row['responses'], $got[$kind]['responses'], $kind);
            self::assertSame((float) $row['pass_rate'], $got[$kind]['pass_rate'], $kind);
            self::assertSame((float) $row['prior'], $got[$kind]['prior'], $kind);
        }
    }

    public function testInverseOfEachOther(): void
    {
        foreach ([1 / 4, 1 / 5, 1 / 6] as $guess) {
            foreach ([-2.5, -1.0, 0.0, 1.3, 2.5] as $b) {
                $rate = Calibrator::expectedPassRate($b, $guess);
                self::assertGreaterThan($guess, $rate);
                self::assertLessThan(1.0, $rate);
                self::assertEqualsWithDelta($b, Calibrator::difficultyFromPassRate($rate, $guess), 0.01);
            }
        }
        self::assertGreaterThan(Calibrator::expectedPassRate(1.0, 0.2), Calibrator::expectedPassRate(-1.0, 0.2));
    }

    public function testSmallSamplesAreSkippedAndBlendedWithPrior(): void
    {
        self::assertSame([], Calibrator::calibrate(['a:1:x' => ['total' => 29, 'correct' => 3, 'guess' => 5.8, 'prior' => 0.0]]));

        $out = Calibrator::calibrate(['num:3:fib' => ['total' => 30, 'correct' => 3, 'guess' => 6.0, 'prior' => 0.0]]);
        $alone = Calibrator::difficultyFromPassRate(0.1, 0.2);
        self::assertGreaterThan(0.0, $out['num:3:fib']['difficulty']);
        self::assertLessThan($alone, $out['num:3:fib']['difficulty']);
    }

    public function testQuestionsWithoutKindAreIgnoredAndOptionsMayBeList(): void
    {
        $legacy = [['id' => 'q1', 'difficulty' => 1, 'correct' => 0, 'options' => 4]];
        self::assertSame([], Calibrator::collect([[$legacy, []]]));

        $q = ['id' => 'q1', 'kind' => 'k:1:a', 'difficulty' => 2, 'correct' => 1, 'options' => ['a', 'b', 'c', 'd']];
        $stats = Calibrator::collect([[[$q], ['q1' => 1]], [[$q], ['q1' => 0]], [[$q], []]]);
        self::assertSame(['k:1:a' => ['total' => 3, 'correct' => 1, 'guess' => 0.75, 'prior' => Model::DIFFICULTY[2]]], $stats);
    }

    /**
     * Моделируем участников N(0,1) на заданиях, которые труднее экспертной оценки на 0.8:
     * калибровка должна восстановить сдвиг. Оценку IQ через Scorer не считаем (его пишет другая задача),
     * поэтому проверяем сами сложности, а не «средний IQ вернулся к 100».
     */
    public function testCalibrationRecoversShiftedDifficulty(): void
    {
        $shift = 0.8;
        mt_srand(1);
        $kinds = [];
        foreach ([1, 2, 3, 4] as $level) {
            foreach (['a', 'b', 'c'] as $name) {
                $kinds["k:$level:$name"] = ['difficulty' => $level, 'options' => 4 + $level % 3];
            }
        }
        $sessions = [];
        for ($p = 0; $p < 1500; $p++) {
            $theta = self::gauss();
            $questions = [];
            $answers = [];
            $i = 0;
            foreach ($kinds as $kind => $spec) {
                $id = 'q' . ++$i;
                $questions[] = ['id' => $id, 'kind' => $kind, 'difficulty' => $spec['difficulty'], 'correct' => 0, 'options' => $spec['options']];
                $prob = Model::probability($theta, Model::DIFFICULTY[$spec['difficulty']] + $shift, 1 / $spec['options']);
                $answers[$id] = mt_rand() / mt_getrandmax() < $prob ? 0 : 1;
            }
            $sessions[] = [$questions, $answers];
        }

        $out = Calibrator::calibrate(Calibrator::collect($sessions));

        self::assertCount(count($kinds), $out);
        $error = 0.0;
        foreach ($out as $row) {
            $error += abs($row['difficulty'] - ($row['prior'] + $shift));
        }
        self::assertLessThan(0.15, $error / count($out));
    }

    private static function gauss(): float
    {
        $u = (mt_rand() + 1) / (mt_getrandmax() + 1);
        $v = mt_rand() / mt_getrandmax();
        return sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
    }
}
