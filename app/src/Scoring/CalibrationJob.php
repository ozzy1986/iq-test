<?php

declare(strict_types=1);

namespace Iq\Scoring;

use Generator;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Time;

/** Ночная калибровка: законченные прохождения → сводка по типам → таблица calibrations. */
final readonly class CalibrationJob
{
    private const int PAGE = 500;

    public function __construct(
        private Database $db,
        private CalibrationRepository $repository,
        private Clock $clock,
    ) {
    }

    /**
     * @return array{finished: int, counted: int, calibrated: int, types: array<string, array{difficulty: float, responses: int, pass_rate: float, prior: float}>}
     */
    public function run(int $minSeconds = Calibrator::MIN_SECONDS): array
    {
        $finished = 0;
        $counted = 0;
        // Считаем на лету: в памяти только сводка по типам, а не все прохождения.
        $honest = (function () use (&$finished, &$counted, $minSeconds): Generator {
            foreach ($this->finishedSessions() as $row) {
                $finished++;
                if ($row['seconds'] < $minSeconds) {
                    continue;
                }
                $counted++;
                yield [$row['questions'], $row['answers']];
            }
        })();

        $types = Calibrator::calibrate(Calibrator::collect($honest));
        $this->repository->save($types, $this->clock->now());

        return ['finished' => $finished, 'counted' => $counted, 'calibrated' => count($types), 'types' => $types];
    }

    /**
     * Первое законченное прохождение каждого профиля: профиль (cookie) выдаётся бесплатно, и скриптом из одного
     * браузера иначе можно набрать сколько угодно «прохождений» и сдвинуть сложности заданий.
     * Постранично по первичному ключу: память не растёт с числом прохождений.
     *
     * @return Generator<int, array{seconds: float, questions: list<array<mixed>>, answers: array<array-key, mixed>}>
     */
    private function finishedSessions(): Generator
    {
        $after = '';
        while (true) {
            $rows = $this->db->all(
                "SELECT s.id, s.created_at, s.finished_at, s.questions, s.answers FROM test_sessions s
                 WHERE s.status = 'finished' AND s.finished_at IS NOT NULL AND s.id > ?
                   AND NOT EXISTS (
                       SELECT 1 FROM test_sessions o
                       WHERE o.profile_id = s.profile_id AND o.status = 'finished' AND o.finished_at IS NOT NULL
                         AND (o.finished_at < s.finished_at OR (o.finished_at = s.finished_at AND o.id < s.id))
                   )
                 ORDER BY s.id LIMIT " . self::PAGE,
                [$after],
            );
            foreach ($rows as $row) {
                if (!is_string($row['id'])) {
                    throw new \UnexpectedValueException('test_sessions.id не строка');
                }
                $after = $row['id'];
                if (!is_string($row['created_at']) || !is_string($row['finished_at'])
                    || !is_string($row['questions']) || !is_string($row['answers'])) {
                    continue;
                }
                $created = Time::fromDb($row['created_at']);
                $ended = Time::fromDb($row['finished_at']);
                $questions = json_decode($row['questions'], true);
                $answers = json_decode($row['answers'], true);
                if (!is_array($questions) || !is_array($answers)) {
                    continue;
                }
                yield [
                    'seconds' => (float) $ended->format('U.u') - (float) $created->format('U.u'),
                    'questions' => array_values(array_filter($questions, is_array(...))),
                    'answers' => $answers,
                ];
            }
            if (count($rows) < self::PAGE) {
                return;
            }
        }
    }
}
