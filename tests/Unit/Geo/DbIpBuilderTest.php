<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Geo;

use Iq\Geo\DbIpBuilder;
use Iq\Geo\GeoFormat;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DbIpBuilderTest extends TestCase
{
    public function testStatsAndMerging(): void
    {
        $b = GeoFixture::build('stats');
        try {
            self::assertSame(13, $b['stats']['rowsIn']);
            self::assertSame(0, $b['stats']['rowsSkipped']);
            $raw = (string) file_get_contents($b['dir'] . '/ipv4.bin');
            $h = GeoFormat::parseHeader(substr($raw, 0, 24), GeoFormat::KIND_V4);
            self::assertNotNull($h);
            self::assertSame($b['stats']['v4'], $h['count']);
            self::assertSame(202611, $h['sourceMonth']);
            self::assertSame(20261123, $h['buildDate']);
            self::assertSame(24 + $h['count'] * 8, strlen($raw));
            // Первая запись начинается с 0.0.0.0 как «неизвестно».
            self::assertSame("\0\0\0\0\0\0\0\0", substr($raw, 24, 8));
            // Соседние записи никогда не совпадают по локации: всё, что можно, слито.
            $prev = null;
            for ($i = 0; $i < $h['count']; $i++) {
                $loc = substr($raw, 24 + $i * 8 + 4, 4);
                self::assertNotSame($prev, $loc, "record $i duplicates the previous location");
                $prev = $loc;
            }
            // gap, AU(x3 слиты), gap, RU, FR, RU(long), gap (включая ZZ), DE, gap, US
            self::assertSame(10, $h['count']);
        } finally {
            GeoFixture::remove($b['base']);
        }
    }

    public function testDeterministic(): void
    {
        $a = GeoFixture::build('det1');
        $b = GeoFixture::build('det2');
        try {
            foreach ([GeoFormat::FILE_V4, GeoFormat::FILE_V6, GeoFormat::FILE_LOC] as $f) {
                self::assertSame(
                    hash_file('sha256', $a['dir'] . '/' . $f),
                    hash_file('sha256', $b['dir'] . '/' . $f),
                    $f,
                );
            }
        } finally {
            GeoFixture::remove($a['base']);
            GeoFixture::remove($b['base']);
        }
    }

    public function testGzipSourceGivesSameResult(): void
    {
        $a = GeoFixture::build('plain');
        $base = GeoFixture::tmp('gz');
        file_put_contents($base . '/s.csv.gz', (string) gzencode(GeoFixture::csv()));
        try {
            (new DbIpBuilder())->build($base . '/s.csv.gz', $base . '/out', 20261123, 202611);
            self::assertSame(
                hash_file('sha256', $a['dir'] . '/ipv6.bin'),
                hash_file('sha256', $base . '/out/ipv6.bin'),
            );
        } finally {
            GeoFixture::remove($a['base']);
            GeoFixture::remove($base);
        }
    }

    public function testRejectsUnsortedSource(): void
    {
        $base = GeoFixture::tmp('uns');
        file_put_contents($base . '/s.csv', "2.0.0.0,2.0.0.255,EU,RU,,A,0,0\n1.0.0.0,1.0.0.255,EU,RU,,B,0,0\n");
        try {
            $this->expectException(RuntimeException::class);
            (new DbIpBuilder())->build($base . '/s.csv', $base . '/out', 1, 1);
        } finally {
            GeoFixture::remove($base);
        }
    }
}
