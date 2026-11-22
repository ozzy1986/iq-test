<?php

declare(strict_types=1);

namespace Iq\Scoring;

use DateTimeImmutable;
use Iq\Infra\Database;
use Iq\Infra\Time;

/** Хранилище откалиброванных сложностей (таблица calibrations). */
final readonly class CalibrationRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Сложности по типам заданий — для подсчёта результата; типов без калибровки здесь нет.
     *
     * @return array<string, float>
     */
    public function loadDifficulties(): array
    {
        $out = [];
        foreach ($this->db->all('SELECT kind, difficulty FROM calibrations') as $row) {
            if (is_string($row['kind']) && is_float($row['difficulty'])) {
                $out[$row['kind']] = $row['difficulty'];
            }
        }
        return $out;
    }

    /** @param array<string, array{difficulty: float, responses: int, pass_rate: float, prior: float}> $calibrated */
    public function save(array $calibrated, DateTimeImmutable $now): void
    {
        $at = Time::toDb($now);
        $this->db->transaction(function () use ($calibrated, $at): void {
            foreach ($calibrated as $kind => $row) {
                // Значения передаём дважды: с ограничением prepares без эмуляции один именованный параметр не повторить.
                $this->db->run(
                    'INSERT INTO calibrations (kind, difficulty, responses, pass_rate, updated_at) VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE difficulty = ?, responses = ?, pass_rate = ?, updated_at = ?',
                    [
                        $kind, $row['difficulty'], $row['responses'], $row['pass_rate'], $at,
                        $row['difficulty'], $row['responses'], $row['pass_rate'], $at,
                    ],
                );
            }
        });
    }
}
