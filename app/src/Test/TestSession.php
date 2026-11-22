<?php

declare(strict_types=1);

namespace Iq\Test;

use DateTimeImmutable;

/**
 * Прохождение теста: задания с верными ответами, ответы человека и посчитанный результат.
 * Неизменяемо: изменения идут через репозиторий, который возвращает новое состояние.
 *
 * @phpstan-import-type QuestionData from Categories
 * @phpstan-type Breakdown array<string, array{correct: int, total: int}>
 */
final readonly class TestSession
{
    /**
     * @param list<QuestionData> $questions
     * @param array<string, int> $answers     id задания ⇒ индекс выбранного варианта
     * @param Breakdown|null $breakdown
     */
    public function __construct(
        public string $id,
        public string $profileId,
        public DateTimeImmutable $createdAt,
        public SessionStatus $status,
        public array $questions,
        public array $answers,
        public ?DateTimeImmutable $finishedAt = null,
        public ?int $correct = null,
        public ?int $iq = null,
        public ?int $iqMargin = null,
        public ?int $percentile = null,
        public ?array $breakdown = null,
        public ?string $email = null,
        public ?string $leadEmail = null,
    ) {
    }

    public function isFinished(): bool
    {
        return $this->status === SessionStatus::Finished;
    }

    /** @return QuestionData|null */
    public function question(string $id): ?array
    {
        foreach ($this->questions as $q) {
            if ($q['id'] === $id) {
                return $q;
            }
        }
        return null;
    }

    public function answeredAll(): bool
    {
        return count($this->answers) >= count($this->questions);
    }

    /** Длительность прохождения в секундах (как int(total_seconds()) в Python). */
    public function durationSec(): int
    {
        if ($this->finishedAt === null) {
            throw new \LogicException('Прохождение не завершено');
        }
        $diff = (float) $this->finishedAt->format('U.u') - (float) $this->createdAt->format('U.u');
        return (int) $diff;
    }
}
