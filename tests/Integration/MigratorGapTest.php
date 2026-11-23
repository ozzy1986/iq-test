<?php

declare(strict_types=1);

namespace Iq\Tests\Integration;

use Iq\Infra\Database;
use Iq\Infra\Migrator;
use Iq\Tests\TestApp;
use PHPUnit\Framework\TestCase;

/**
 * Миграции из параллельных веток приходят не по порядку: 004 может попасть в базу раньше 003.
 * Пропущенный номер должен примениться позже, а не потеряться навсегда.
 */
final class MigratorGapTest extends TestCase
{
    private string $dir;
    private Database $db;

    protected function setUp(): void
    {
        $this->db = TestApp::boot()->get(Database::class);
        $this->dir = sys_get_temp_dir() . '/iq-migrator-gap-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/m', 0777, true);
        $this->db->run('DROP TABLE IF EXISTS gap_schema_probe');
    }

    protected function tearDown(): void
    {
        $this->db->run('DROP TABLE IF EXISTS gap_schema_probe');
        array_map('unlink', glob($this->dir . '/m/*') ?: []);
        @unlink($this->dir . '/version');
        @rmdir($this->dir . '/m');
        @rmdir($this->dir);
    }

    public function testLateLowerNumberedMigrationIsStillApplied(): void
    {
        // Собственная таблица учёта: тест не трогает настоящую schema_migrations.
        $migrator = new Migrator($this->db, $this->dir . '/m', $this->dir . '/version', 'gap_schema_probe');

        file_put_contents($this->dir . '/m/001_a.sql', "DO 1;\n");
        file_put_contents($this->dir . '/m/004_d.sql', "DO 4;\n");
        $migrator->ensureUpToDate();
        self::assertSame([1, 4], $this->applied());

        file_put_contents($this->dir . '/m/003_c.sql', "DO 3;\n");
        $migrator->ensureUpToDate();
        self::assertSame([1, 3, 4], $this->applied());

        // Всё применено: повторный вызов не ходит в базу за блокировкой и ничего не меняет.
        $migrator->ensureUpToDate();
        self::assertSame([1, 3, 4], $this->applied());
    }

    /** @return list<int> */
    private function applied(): array
    {
        return array_map(
            static fn (array $r): int => is_int($r['version']) ? $r['version'] : -1,
            $this->db->all('SELECT version FROM gap_schema_probe ORDER BY version'),
        );
    }
}
