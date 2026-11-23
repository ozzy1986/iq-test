<?php

declare(strict_types=1);

namespace Iq\Experiments;

use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Time;

/**
 * Варианты экспериментов для посетителя. Вариант считается детерминированно по хэшу, но первый показ
 * фиксируется в experiment_assignments: если запись есть, она главнее хэша — смена весов не перекидывает
 * старых посетителей. Ботам записи не создаются (вариант всё равно считается, страница та же).
 */
final readonly class Assigner
{
    public function __construct(
        private Registry $registry,
        private Database $db,
        private Clock $clock,
    ) {
    }

    /**
     * Не больше двух запросов: чтение назначений (пропускается для только что выданного посетителя — у него их
     * нет) и одна многострочная вставка недостающих; у вернувшегося посетителя обычно только чтение.
     *
     * @param bool $persist записывать ли первый показ (false — бот)
     * @param bool $fresh   посетитель выдан этим запросом: назначений у него ещё нет
     * @return array<string, string> эксперимент → вариант, в порядке реестра
     */
    public function assign(string $visitorId, bool $persist, bool $fresh): array
    {
        $active = $this->registry->active();
        if ($active === []) {
            return [];
        }
        $stored = $persist && !$fresh ? $this->stored($visitorId, array_keys($active)) : [];

        $out = [];
        $missing = [];
        foreach ($active as $key => $variants) {
            $out[$key] = $stored[$key] ?? self::variant($key, $visitorId, $variants);
            if (!isset($stored[$key])) {
                $missing[$key] = $out[$key];
            }
        }
        if ($persist && $missing !== []) {
            $this->insert($visitorId, $missing);
        }
        return $out;
    }

    /**
     * Вариант по sha256(ключ:посетитель): первые 4 байта — число, его остаток от суммы весов попадает в отрезок варианта.
     *
     * @param array<string, int> $variants
     */
    public static function variant(string $key, string $visitorId, array $variants): string
    {
        $unpacked = unpack('N', hash('sha256', $key . ':' . $visitorId, true));
        $n = is_array($unpacked) && is_int($unpacked[1] ?? null) ? $unpacked[1] : 0;
        $point = $n % array_sum($variants);
        $last = '';
        foreach ($variants as $name => $weight) {
            $name = (string) $name;
            if ($weight <= 0) {
                continue;
            }
            $last = $name;
            if ($point < $weight) {
                return $name;
            }
            $point -= $weight;
        }
        return $last;
    }

    /**
     * @param list<string> $keys
     * @return array<string, string>
     */
    private function stored(string $visitorId, array $keys): array
    {
        $out = [];
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));
        foreach ($this->db->all(
            "SELECT experiment, variant FROM experiment_assignments WHERE visitor_id = ? AND experiment IN ($placeholders)",
            [$visitorId, ...$keys],
        ) as $row) {
            if (is_string($row['experiment']) && is_string($row['variant'])) {
                $out[$row['experiment']] = $row['variant'];
            }
        }
        return $out;
    }

    /** @param array<string, string> $variants */
    private function insert(string $visitorId, array $variants): void
    {
        $now = Time::toDb($this->clock->now());
        $rows = [];
        $params = [];
        foreach ($variants as $key => $variant) {
            $rows[] = '(?, ?, ?, ?)';
            array_push($params, $visitorId, $key, $variant, $now);
        }
        // IGNORE: параллельная загрузка страницы тем же посетителем могла записать первой — её запись и остаётся.
        $this->db->run('INSERT IGNORE INTO experiment_assignments (visitor_id, experiment, variant, assigned_at) VALUES ' . implode(', ', $rows), $params);
    }
}
