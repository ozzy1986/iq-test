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

    /** Многострочная строка внутри SET не режется: «;» в ней нет, точка с запятой — только в конце команды. */
    public function testPendingPaymentsMigrationParses(): void
    {
        $statements = Migrator::statements((string) file_get_contents(dirname(__DIR__, 3) . '/app/migrations/002_pending_payments.sql'));
        self::assertCount(5, $statements);
        self::assertStringStartsWith('SET @iq_ddl', $statements[0]);
        self::assertStringContainsString('ADD KEY ix_payments_status (status, created_at)', $statements[0]);
        self::assertSame(['PREPARE iq_stmt FROM @iq_ddl', 'EXECUTE iq_stmt', 'DEALLOCATE PREPARE iq_stmt'], array_slice($statements, 1, 3));
        self::assertStringStartsWith('UPDATE payments p JOIN test_sessions', $statements[4]);
    }
}
