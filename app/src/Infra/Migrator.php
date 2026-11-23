<?php

declare(strict_types=1);

namespace Iq\Infra;

/**
 * Применяет app/migrations/NNN_*.sql по порядку.
 *
 * Обычный запрос в БД за проверкой не ходит: номер последней применённой миграции лежит
 * в app/var/schema.version и сравнивается с номером последнего файла. При расхождении —
 * GET_LOCK, чтобы два одновременных запроса не применили одну миграцию дважды (имя — с приставкой базы,
 * Database::lockName: имена блокировок общие для всего сервера MySQL).
 * DDL в MySQL не откатывается, поэтому каждая миграция должна быть идемпотентной. Команды миграций идут
 * текстовым протоколом (exec): так в них работают PREPARE/EXECUTE — ими пишутся проверки «колонки ещё нет»,
 * ведь ADD COLUMN IF NOT EXISTS в MySQL 8 нет.
 */
final class Migrator
{
    public function __construct(
        private readonly Database $db,
        private readonly string $dir,
        private readonly string $versionFile,
    ) {
    }

    public function ensureUpToDate(): void
    {
        $files = $this->files();
        $latest = $files === [] ? 0 : array_key_last($files);
        if ($this->cachedVersion() >= $latest) {
            return;
        }
        $this->migrate($files);
    }

    /** @param array<int, string> $files */
    private function migrate(array $files): void
    {
        $lock = $this->db->lockName('migrate');
        $got = $this->db->one('SELECT GET_LOCK(?, 30) AS ok', [$lock]);
        if (($got['ok'] ?? null) !== 1) {
            throw new \RuntimeException('Не удалось получить блокировку миграций');
        }
        try {
            $this->db->run('CREATE TABLE IF NOT EXISTS schema_migrations (
                version INT UNSIGNED NOT NULL PRIMARY KEY,
                applied_at DATETIME(3) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=ascii');
            $row = $this->db->one('SELECT COALESCE(MAX(version), 0) AS v FROM schema_migrations');
            $current = is_int($row['v'] ?? null) ? $row['v'] : 0;
            foreach ($files as $version => $path) {
                if ($version <= $current) {
                    continue;
                }
                foreach (self::statements((string) file_get_contents($path)) as $sql) {
                    $this->db->pdo()->exec($sql);
                }
                $this->db->run('INSERT INTO schema_migrations (version, applied_at) VALUES (?, UTC_TIMESTAMP(3))', [$version]);
                $current = $version;
            }
            $this->writeVersion($current);
        } finally {
            $this->db->run('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** @return array<int, string> номер => путь, по возрастанию */
    private function files(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*.sql') ?: [] as $path) {
            if (preg_match('/^(\d+)_/', basename($path), $m) === 1) {
                $out[(int) $m[1]] = $path;
            }
        }
        ksort($out);
        return $out;
    }

    private function cachedVersion(): int
    {
        $raw = @file_get_contents($this->versionFile);
        return $raw === false ? 0 : (int) trim($raw);
    }

    private function writeVersion(int $version): void
    {
        $dir = dirname($this->versionFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        @file_put_contents($this->versionFile, (string) $version, LOCK_EX);
    }

    /**
     * Делит SQL-файл на команды по «;» в конце строки. Строки-комментарии «--» отбрасываются.
     *
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $lines = array_filter(
            // Не \R: без /u он совпадает с байтом 0x85 внутри кириллицы («х» = D1 85) и режет символы.
            preg_split('/\r\n|\n|\r/', $sql) ?: [],
            static fn (string $l): bool => !str_starts_with(ltrim($l), '--'),
        );
        $parts = preg_split('/;\s*$/m', implode("\n", $lines)) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn (string $s): bool => $s !== ''));
    }
}
