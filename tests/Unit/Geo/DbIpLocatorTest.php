<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Geo;

use Iq\Geo\DbIpLocator;
use Iq\Geo\GeoPoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DbIpLocatorTest extends TestCase
{
    private static string $base;
    private static ?DbIpLocator $geo = null;

    public static function setUpBeforeClass(): void
    {
        $b = GeoFixture::build('loc');
        self::$base = $b['base'];
        self::$geo = new DbIpLocator($b['dir']);
    }

    public static function tearDownAfterClass(): void
    {
        self::$geo = null; // закрывает файлы: на Windows иначе папку не удалить
        GeoFixture::remove(self::$base);
    }

    private static function geo(): DbIpLocator
    {
        return self::$geo ?? throw new \LogicException('not initialised');
    }

    /** @return iterable<string, array{string, ?string, ?string}> */
    public static function hits(): iterable
    {
        yield 'v4 start' => ['1.0.0.0', 'AU', 'South Brisbane'];
        yield 'v4 inside merged' => ['1.0.1.77', 'AU', 'South Brisbane'];
        yield 'v4 end of merged (lowercase country uppercased)' => ['1.0.2.255', 'AU', 'South Brisbane'];
        yield 'cyrillic start' => ['1.0.10.0', 'RU', 'Москва'];
        yield 'cyrillic end' => ['1.0.10.255', 'RU', 'Москва'];
        yield 'accented' => ['1.0.11.5', 'FR', 'Besançon'];
        yield 'country only' => ['30.0.0.9', 'DE', null];
        yield 'v6 start' => ['2a02:6b8::', 'RU', 'Москва'];
        yield 'v6 inside' => ['2a02:6b8::feed:0ff', 'RU', 'Москва'];
        yield 'v6 end of first, merged with next' => ['2a02:6b8:ffff:ffff:ffff:ffff:ffff:ffff', 'RU', 'Москва'];
        yield 'v6 start of merged next' => ['2a02:6b9::', 'RU', 'Москва'];
        yield 'v6 end of merged' => ['2a02:6b9:0:ffff:ffff:ffff:ffff:ffff', 'RU', 'Москва'];
        yield 'v6 berlin' => ['2a03::ffff', 'DE', 'Berlin'];
        yield 'v6 city without country' => ['2a03::1:10', 'DE', 'Zürich'];
        yield 'v4-mapped' => ['::ffff:1.0.10.1', 'RU', 'Москва'];
        yield 'v4-mapped hex' => ['::ffff:0100:0a01', 'RU', 'Москва'];
    }

    #[DataProvider('hits')]
    public function testHits(string $ip, ?string $country, ?string $city): void
    {
        self::assertEquals(new GeoPoint($country, $city), self::geo()->locate($ip));
    }

    /** @return iterable<string, array{string}> */
    public static function misses(): iterable
    {
        yield 'gap after merged end (end+1)' => ['1.0.3.0'];
        yield 'gap middle' => ['1.0.5.5'];
        yield 'gap after last of range' => ['1.0.13.0'];
        yield 'before first record' => ['0.0.0.1'];
        yield 'explicit ZZ' => ['20.0.0.5'];
        yield 'after ZZ range' => ['20.0.1.0'];
        yield 'v6 gap after end' => ['2a03::2:0'];
        yield 'v6 gap before' => ['2a02:6b7::1'];
        yield 'v6 unrelated' => ['2606:4700::1111'];
        yield 'empty' => [''];
        yield 'garbage' => ['not an ip'];
        yield 'v4 with port' => ['1.0.0.1:80'];
        yield 'zone id' => ['fe80::1%eth0'];
        yield 'v4 octet overflow' => ['1.0.0.256'];
        yield 'reserved 240/4 (even though the fixture has data)' => ['255.255.255.255'];
        yield 'loopback' => ['127.0.0.1'];
        yield 'private 10' => ['10.1.2.3'];
        yield 'private 192.168' => ['192.168.1.1'];
        yield 'private 172.16' => ['172.16.5.5'];
        yield 'link-local' => ['169.254.1.1'];
        yield 'v6 loopback' => ['::1'];
        yield 'v6 unique local' => ['fd00::1'];
        yield 'v6 link-local' => ['fe80::1'];
        yield 'mapped private' => ['::ffff:10.0.0.1'];
        yield 'mapped loopback' => ['::ffff:127.0.0.1'];
    }

    #[DataProvider('misses')]
    public function testMisses(string $ip): void
    {
        self::assertNull(self::geo()->locate($ip));
    }

    public function testLongCityIsCutOnCharBoundary(): void
    {
        $p = self::geo()->locate('1.0.12.7');
        self::assertNotNull($p);
        self::assertSame('RU', $p->country);
        self::assertNotNull($p->city);
        self::assertLessThanOrEqual(64, strlen($p->city));
        self::assertTrue(mb_check_encoding($p->city, 'UTF-8'));
        self::assertStringStartsWith('Нижний Новгород', $p->city);
        self::assertNotSame('', $p->city);
        self::assertStringStartsWith($p->city, GeoFixture::LONG_CITY);
    }

    public function testMissingDataReturnsNull(): void
    {
        $geo = new DbIpLocator(sys_get_temp_dir() . '/iq_geo_does_not_exist');
        self::assertNull($geo->locate('1.0.0.1'));
        self::assertNull($geo->locate('2a03::1'));
    }

    public function testCorruptDataReturnsNull(): void
    {
        $dir = GeoFixture::tmp('bad');
        file_put_contents($dir . '/ipv4.bin', 'garbage');
        file_put_contents($dir . '/ipv6.bin', '');
        file_put_contents($dir . '/locations.bin', 'IQGE');
        try {
            $geo = new DbIpLocator($dir);
            self::assertNull($geo->locate('1.0.0.1'));
            self::assertNull($geo->locate('2a03::1'));
        } finally {
            GeoFixture::remove($dir);
        }
    }

    public function testTruncatedFileIsRejected(): void
    {
        $b = GeoFixture::build('trunc');
        try {
            $path = $b['dir'] . '/ipv4.bin';
            file_put_contents($path, substr((string) file_get_contents($path), 0, 30));
            self::assertNull((new DbIpLocator($b['dir']))->locate('1.0.0.1'));
        } finally {
            GeoFixture::remove($b['base']);
        }
    }
}
