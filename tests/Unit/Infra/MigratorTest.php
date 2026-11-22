<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Infra;

use Iq\Infra\Migrator;
use PHPUnit\Framework\TestCase;

final class MigratorTest extends TestCase
{
    public function testSplitsStatementsAndDropsCommentLines(): void
    {
        $sql = "-- комментарий; с точкой с запятой\nCREATE TABLE a (x INT);\n\n  -- ещё\nCREATE TABLE b (\n  y INT COMMENT 'a | b'\n);\n";
        self::assertSame(
            ['CREATE TABLE a (x INT)', "CREATE TABLE b (\n  y INT COMMENT 'a | b'\n)"],
            Migrator::statements($sql),
        );
    }

    public function testInitialMigrationParses(): void
    {
        $statements = Migrator::statements((string) file_get_contents(dirname(__DIR__, 3) . '/app/migrations/001_init.sql'));
        self::assertCount(6, $statements);
        foreach ($statements as $s) {
            self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS', $s);
        }
    }
}
