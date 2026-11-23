<?php

declare(strict_types=1);

namespace Iq\Test;

use DateTimeImmutable;
use Iq\Infra\Database;
use Iq\Infra\Time;

/**
 * Хранение прохождений (таблица test_sessions). JSON-поля — задания, ответы, разбивка.
 * MySQL хранит JSON-объекты с отсортированными ключами: порядок ключей после чтения не гарантирован,
 * поэтому код опирается на ключи, а порядок задают списки (Categories::TITLES, порядок заданий).
 *
 * @phpstan-import-type QuestionData from Categories
 * @phpstan-import-type Breakdown from TestSession
 */
final readonly class TestSessionRepository
{
    private const string COLUMNS = 'id, profile_id, created_at, finished_at, status, questions, answers,
        correct, iq, iq_margin, percentile, breakdown, email, lead_email';

    public function __construct(private Database $db)
    {
    }

    /** $visitorId — посетитель из cookie статистики (docs/analytics.md, §1), может не быть. */
    public function insert(TestSession $s, ?string $visitorId = null): void
    {
        $this->db->run(
            'INSERT INTO test_sessions (id, profile_id, visitor_id, created_at, status, questions, answers) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$s->id, $s->profileId, $visitorId, Time::toDb($s->createdAt), $s->status->value, self::encode($s->questions), self::encodeAnswers($s->answers)],
        );
    }

    /** $forUpdate — блокировка строки до конца транзакции (вызывать внутри Database::transaction). */
    public function find(string $id, bool $forUpdate = false): ?TestSession
    {
        $row = $this->db->one('SELECT ' . self::COLUMNS . ' FROM test_sessions WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
        return $row === null ? null : self::hydrate($row);
    }

    /** @param array<string, int> $answers */
    public function saveAnswers(string $id, array $answers): void
    {
        $this->db->run('UPDATE test_sessions SET answers = ? WHERE id = ?', [self::encodeAnswers($answers), $id]);
    }

    /** @param Breakdown $breakdown */
    public function markFinished(string $id, DateTimeImmutable $at, int $correct, int $iq, int $margin, int $percentile, array $breakdown): void
    {
        $this->db->run(
            "UPDATE test_sessions SET status = 'finished', finished_at = ?, correct = ?, iq = ?, iq_margin = ?, percentile = ?, breakdown = ?
             WHERE id = ? AND status = 'started'",
            [Time::toDb($at), $correct, $iq, $margin, $percentile, self::encode($breakdown), $id],
        );
    }

    public function setEmail(string $id, string $email): void
    {
        $this->db->run('UPDATE test_sessions SET email = ? WHERE id = ?', [$email, $id]);
    }

    public function setLeadEmail(string $id, string $email): void
    {
        $this->db->run('UPDATE test_sessions SET lead_email = ? WHERE id = ?', [$email, $id]);
    }

    /**
     * Завершённые прохождения профиля по времени завершения — для графика динамики.
     *
     * @return list<array{id: string, finished_at: DateTimeImmutable, iq: int}>
     */
    public function finishedByProfile(string $profileId): array
    {
        $out = [];
        foreach ($this->db->all(
            "SELECT id, finished_at, iq FROM test_sessions WHERE profile_id = ? AND status = 'finished' ORDER BY finished_at, id",
            [$profileId],
        ) as $row) {
            $out[] = ['id' => self::str($row['id']), 'finished_at' => Time::fromDb(self::str($row['finished_at'])), 'iq' => self::int($row['iq'])];
        }
        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): TestSession
    {
        /** @var list<QuestionData> $questions */
        $questions = self::decode($row['questions']);
        /** @var array<string, int> $answers */
        $answers = self::decode($row['answers']);
        /** @var Breakdown|null $breakdown */
        $breakdown = $row['breakdown'] === null ? null : self::decode($row['breakdown']);

        return new TestSession(
            id: self::str($row['id']),
            profileId: self::str($row['profile_id']),
            createdAt: Time::fromDb(self::str($row['created_at'])),
            status: SessionStatus::from(self::str($row['status'])),
            questions: $questions,
            answers: $answers,
            finishedAt: $row['finished_at'] === null ? null : Time::fromDb(self::str($row['finished_at'])),
            correct: $row['correct'] === null ? null : self::int($row['correct']),
            iq: $row['iq'] === null ? null : self::int($row['iq']),
            iqMargin: $row['iq_margin'] === null ? null : self::int($row['iq_margin']),
            percentile: $row['percentile'] === null ? null : self::int($row['percentile']),
            breakdown: $breakdown,
            email: $row['email'] === null ? null : self::str($row['email']),
            leadEmail: $row['lead_email'] === null ? null : self::str($row['lead_email']),
        );
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * Ответы всегда объект JSON, даже пустые ({} а не []).
     *
     * @param array<string, int> $answers
     */
    private static function encodeAnswers(array $answers): string
    {
        return $answers === [] ? '{}' : self::encode($answers);
    }

    /** @return array<mixed> */
    private static function decode(mixed $json): array
    {
        $data = json_decode(self::str($json), true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \UnexpectedValueException('В test_sessions ожидался JSON-массив или объект');
        }
        return $data;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : throw new \UnexpectedValueException('Ожидалась строка из БД');
    }

    private static function int(mixed $v): int
    {
        return is_int($v) ? $v : throw new \UnexpectedValueException('Ожидалось целое из БД');
    }
}
