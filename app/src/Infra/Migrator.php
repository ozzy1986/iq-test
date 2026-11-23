<?php

declare(strict_types=1);

namespace Iq\Infra;

/**
 * Применяет app/migrations/NNN_*.sql по порядку.
 *
 * Обычный запрос в БД за проверкой не ходит: список применённых номеров лежит в app/var/schema.version
 * и сравнивается со списком файлов. Учитывается именно набор номеров, а не максимум: миграции из
 * параллельных веток приходят не по порядку, и 003, попавшая в базу после 004, всё равно применится. При расхождении —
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
        private readonly string $table = 'schema_migrations',
    ) {
        if (preg_match('/^[a-z_]{1,64}$/D', $table) !== 1) {
            throw new \InvalidArgumentException('Недопустимое имя таблицы миграций');
        }
    }

    public function ensureUpToDate(): void
    {
        $files = $this->files();
        if ($this->cachedVersions() === self::fingerprint(array_keys($files))) {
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
            $this->db->run("CREATE TABLE IF NOT EXISTS `{$this->table}` (
                version INT UNSIGNED NOT NULL PRIMARY KEY,
                applied_at DATETIME(3) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=ascii");
            $applied = [];
            foreach ($this->db->all("SELECT version FROM `{$this->table}`") as $row) {
                if (is_int($row['version'] ?? null)) {
                    $applied[$row['version']] = true;
                }
            }
            foreach ($files as $version => $path) {
                if (isset($applied[$version])) {
                    continue;
                }
                foreach (self::statements((string) file_get_contents($path)) as $sql) {
                    $this->db->pdo()->exec($sql);
                }
                $this->db->run("INSERT INTO `{$this->table}` (version, applied_at) VALUES (?, UTC_TIMESTAMP(3))", [$version]);
                $applied[$version] = true;
            }
            $this->writeVersions(self::fingerprint(array_keys($applied)));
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

    /** @param list<int> $versions */
    private static function fingerprint(array $versions): string
    {
        sort($versions);
        return implode(',', $versions);
    }

    private function cachedVersions(): ?string
    {
        $raw = @file_get_contents($this->versionFile);
        return $raw === false ? null : trim($raw);
    }

    private function writeVersions(string $fingerprint): void
    {
        $dir = dirname($this->versionFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        @file_put_contents($this->versionFile, $fingerprint, LOCK_EX);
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
