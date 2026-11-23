<?php

declare(strict_types=1);

namespace Iq\Analytics;

use Iq\Infra\Database;

/**
 * Активное время на вопрос (docs/analytics.md, §4): браузер присылает с ответом миллисекунды, пока вкладка была
 * видима, сервер прибавляет их к сумме и считает ответы. Пишется в транзакции ответа — одним запросом.
 */
final readonly class QuestionTimings
{
    /** Больше 10 минут на один заход к вопросу — не «думал», а ушёл; обрезаем, чтобы не портить средние. */
    public const int MAX_MS = 600_000;

    public function __construct(private Database $db)
    {
    }

    /** @param int|null $ms null — клиент время не прислал (старая версия): только счётчик ответов */
    public function add(string $sessionId, string $questionId, ?int $ms): void
    {
        $ms = $ms === null ? 0 : max(0, min(self::MAX_MS, $ms));
        $this->db->run(
            'INSERT INTO question_timings (session_id, question_id, ms_active, answers_count) VALUES (?, ?, ?, 1) AS new
             ON DUPLICATE KEY UPDATE ms_active = LEAST(question_timings.ms_active + new.ms_active, 4294967295),
                 answers_count = LEAST(question_timings.answers_count + 1, 65535)',
            [$sessionId, $questionId, $ms],
        );
    }
}
