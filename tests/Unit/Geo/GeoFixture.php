<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Geo;

use Iq\Geo\DbIpBuilder;

/** Маленький рукописный CSV в формате DB-IP и сборка его тем же конвертером, что и боевую базу. */
final class GeoFixture
{
    public const LONG_CITY = 'Нижний Новгород и ещё очень длинное название населённого пункта';

    public static function csv(): string
    {
        return implode("\n", [
            '1.0.0.0,1.0.0.255,OC,AU,Queensland,"South Brisbane",-27.4,153.0',
            '1.0.1.0,1.0.1.255,OC,AU,Queensland,"South Brisbane",-27.4,153.0',
            '1.0.2.0,1.0.2.255,OC,au,Other,"South Brisbane",-27.4,153.0',
            '1.0.10.0,1.0.10.255,EU,RU,Moscow,Москва,55.7,37.6',
            '1.0.11.0,1.0.11.255,EU,FR,Doubs,Besançon,47.2,6.0',
            '1.0.12.0,1.0.12.255,EU,RU,X,"' . self::LONG_CITY . '",0,0',
            '20.0.0.0,20.0.0.255,ZZ,ZZ,,,0,0',
            '30.0.0.0,30.0.0.255,EU,DE,,,0,0',
            '255.255.255.0,255.255.255.255,NA,US,CA,"San José",0,0',
            '2a02:6b8::,2a02:6b8:ffff:ffff:ffff:ffff:ffff:ffff,EU,RU,Moscow,Москва,55.7,37.6',
            '2a02:6b9::,2a02:6b9:0:ffff:ffff:ffff:ffff:ffff,EU,RU,Moscow,Москва,55.7,37.6',
            '2a03::,2a03::ffff,EU,DE,Berlin,Berlin,52.5,13.4',
            '2a03::1:0,2a03::1:ffff,EU,DE,,Zürich,47.3,8.5',
            '',
        ]);
    }

    /** @return string новая пустая временная папка */
    public static function tmp(string $name): string
    {
        $dir = sys_get_temp_dir() . '/iq_geo_' . $name . '_' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);

        return $dir;
    }

    /** @return array{base: string, dir: string, stats: array<string, int>} dir — папка с готовыми .bin */
    public static function build(string $name = 'geo', ?string $csv = null): array
    {
        $base = self::tmp($name);
        file_put_contents($base . '/src.csv', $csv ?? self::csv());
        $stats = (new DbIpBuilder())->build($base . '/src.csv', $base . '/out', 20261123, 202611);

        return ['base' => $base, 'dir' => $base . '/out', 'stats' => $stats];
    }

    public static function remove(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . '/' . $f;
            is_dir($p) ? self::remove($p) : unlink($p);
        }
        rmdir($dir);
    }
}
