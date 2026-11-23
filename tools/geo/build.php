<?php

declare(strict_types=1);

/**
 * Сборка бинарной базы гео из DB-IP «IP to City Lite» (CC BY 4.0).
 *
 *   php tools/geo/build.php [путь/к/dbip-city-lite-YYYY-MM.csv.gz] [выходная_папка]
 *
 * Без аргументов берёт самый свежий файл из tools/geo/raw/ и пишет в app/data/geo/.
 */

use Iq\Geo\DbIpBuilder;

require __DIR__ . '/../../app/vendor/autoload.php';

$root = dirname(__DIR__, 2);
$source = $argv[1] ?? null;
if ($source === null) {
    $found = glob($root . '/tools/geo/raw/dbip-city-lite-*.csv*');
    if ($found === false || $found === []) {
        fwrite(STDERR, "No source file: put dbip-city-lite-YYYY-MM.csv.gz into tools/geo/raw/\n");
        exit(1);
    }
    sort($found);
    $source = (string) end($found);
}
$out = $argv[2] ?? $root . '/app/data/geo';

if (preg_match('/(\d{4})-(\d{2})/', basename($source), $m) !== 1) {
    fwrite(STDERR, "Cannot read source month from file name: $source\n");
    exit(1);
}
$month = (int) ($m[1] . $m[2]);

$started = microtime(true);
$stats = (new DbIpBuilder())->build($source, $out, (int) gmdate('Ymd'), $month);

printf("source: %s (month %d)\n", basename($source), $month);
printf("rows in: %d (skipped %d)\n", $stats['rowsIn'], $stats['rowsSkipped']);
printf("records: ipv4 %d, ipv6 %d, locations %d\n", $stats['v4'], $stats['v6'], $stats['locations']);
foreach (['ipv4.bin', 'ipv6.bin', 'locations.bin'] as $f) {
    printf("%-14s %s bytes\n", $f, number_format((int) filesize($out . '/' . $f), 0, '.', ' '));
}
printf("total: %.1f MB, %.1f s, peak mem %.1f MB\n", $stats['bytes'] / 1048576, microtime(true) - $started, memory_get_peak_usage(true) / 1048576);
