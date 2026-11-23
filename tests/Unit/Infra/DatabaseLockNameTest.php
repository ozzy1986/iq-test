<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Infra;

use Iq\Infra\Database;
use PHPUnit\Framework\TestCase;

/**
 * Имена GET_LOCK общие для всего сервера MySQL (на виртуальном хостинге — и для соседей):
 * у каждой базы — своя приставка, иначе чужое приложение с тем же именем блокировки ждало бы нас.
 */
final class DatabaseLockNameTest extends TestCase
{
    private static function db(string $name): Database
    {
        return new Database(['host' => '', 'port' => 0, 'name' => $name, 'user' => '', 'pass' => '']);
    }

    public function testPrefixIsDerivedFromTheDatabaseName(): void
    {
        $prefix = 'iq:' . substr(sha1('cv55478_iq'), 0, 8) . ':';
        self::assertSame($prefix . 'migrate', self::db('cv55478_iq')->lockName('migrate'));
        self::assertNotSame(self::db('a')->lockName('migrate'), self::db('b')->lockName('migrate'));
    }

    public function testProfileLockFitsMysqlLimit(): void
    {
        $name = self::db('cv55478_iq')->lockName('billing:' . str_repeat('f', 36));
        self::assertLessThanOrEqual(64, strlen($name));
    }

    public function testTooLongNameIsRejected(): void
    {
        $this->expectException(\LengthException::class);
        self::db('x')->lockName(str_repeat('a', 60));
    }
}
