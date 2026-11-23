<?php

declare(strict_types=1);

namespace Iq\Geo;

use Iq\Analytics\Geo;
use Iq\Analytics\GeoLocator;

/**
 * Поиск страны и города по IP в бинарной базе, собранной из DB-IP «City Lite» (см. GeoFormat).
 * Двоичный поиск через fseek/fread: файлы в память целиком не грузятся, открываются лениво и один раз.
 * Любая проблема с данными (нет файла, битый заголовок) даёт null: на пути запроса исключений быть не должно.
 */
final class DbIpLocator implements GeoLocator
{
    /** @var array{h: resource, count: int}|false|null null — ещё не открывали, false — недоступен */
    private array|false|null $v4 = null;
    /** @var array{h: resource, count: int}|false|null */
    private array|false|null $v6 = null;
    /** @var array{h: resource, count: int}|false|null */
    private array|false|null $loc = null;

    public function __construct(private readonly string $dir)
    {
    }

    public function __destruct()
    {
        foreach ([$this->v4, $this->v6, $this->loc] as $f) {
            if (is_array($f)) {
                fclose($f['h']);
            }
        }
    }

    public function locate(string $ip): ?Geo
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bin = inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xFF\xFF")) {
            // IPv4-mapped: дальше работаем как с обычным IPv4 (PHP считает весь ::ffff:0:0/96 зарезервированным).
            $bin = substr($bin, 12);
            $ip = (string) inet_ntop($bin);
        }
        // Приватные, loopback, link-local и зарезервированные диапазоны в базе не нужны.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }

        $index = strlen($bin) === 4
            ? $this->search($this->file($this->v4, GeoFormat::FILE_V4, GeoFormat::KIND_V4), $bin, 4)
            : $this->search($this->file($this->v6, GeoFormat::FILE_V6, GeoFormat::KIND_V6), $bin, 16);
        if ($index === null || $index === 0) {
            return null;
        }

        return $this->point($index);
    }

    /**
     * @param array{h: resource, count: int}|false $f
     * @param 4|16 $width
     * @return int|null индекс локации записи с наибольшим start <= $key
     */
    private function search(array|false $f, string $key, int $width): ?int
    {
        if ($f === false || $f['count'] === 0) {
            return null;
        }
        $size = $width + 4;
        $lo = 0;
        $hi = $f['count'] - 1;
        $found = null;
        while ($lo <= $hi) {
            $mid = intdiv($lo + $hi, 2);
            if (fseek($f['h'], GeoFormat::HEADER_SIZE + $mid * $size) !== 0) {
                return null;
            }
            $rec = fread($f['h'], $size);
            if ($rec === false || strlen($rec) !== $size) {
                return null;
            }
            if (substr($rec, 0, $width) <= $key) {
                $found = $rec;
                $lo = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }
        if ($found === null) {
            return null;
        }

        return self::u32($found, $width);
    }

    private static function u32(string $s, int $offset): ?int
    {
        $u = unpack('N', $s, $offset);

        return $u !== false && is_int($u[1]) ? $u[1] : null;
    }

    private function point(int $index): ?Geo
    {
        $f = $this->file($this->loc, GeoFormat::FILE_LOC, GeoFormat::KIND_LOC);
        if ($f === false || $index >= $f['count']) {
            return null;
        }
        if (fseek($f['h'], GeoFormat::HEADER_SIZE + $index * 4) !== 0) {
            return null;
        }
        $o = fread($f['h'], 8);
        if ($o === false || strlen($o) !== 8) {
            return null;
        }
        $from = self::u32($o, 0);
        $to = self::u32($o, 4);
        $len = $from === null || $to === null ? 0 : $to - $from;
        if ($from === null || $len < 1 || $len > 256) {
            return null;
        }
        $base = GeoFormat::HEADER_SIZE + ($f['count'] + 1) * 4;
        if (fseek($f['h'], $base + $from) !== 0) {
            return null;
        }
        $s = fread($f['h'], $len);
        if ($s === false) {
            return null;
        }
        $parts = explode("\t", $s, 2);
        $country = $parts[0] === '' ? null : $parts[0];
        $city = ($parts[1] ?? '') === '' ? null : $parts[1];
        if ($country === null && $city === null) {
            return null;
        }

        return new Geo($country, $city);
    }

    /**
     * @param array{h: resource, count: int}|false|null $slot
     * @param-out array{h: resource, count: int}|false $slot
     * @return array{h: resource, count: int}|false
     */
    private function file(array|false|null &$slot, string $name, int $kind): array|false
    {
        if ($slot !== null) {
            return $slot;
        }
        $slot = $this->open($this->dir . '/' . $name, $kind);

        return $slot;
    }

    /** @return array{h: resource, count: int}|false */
    private function open(string $path, int $kind): array|false
    {
        $h = @fopen($path, 'rb');
        if ($h === false) {
            return false;
        }
        $header = $this->readHeader($h, $kind);
        if ($header === null) {
            fclose($h);

            return false;
        }
        $size = fstat($h)['size'] ?? 0;
        $expected = match ($kind) {
            GeoFormat::KIND_V4 => GeoFormat::HEADER_SIZE + $header['count'] * GeoFormat::V4_RECORD,
            GeoFormat::KIND_V6 => GeoFormat::HEADER_SIZE + $header['count'] * GeoFormat::V6_RECORD,
            default => GeoFormat::HEADER_SIZE + ($header['count'] + 1) * 4,
        };
        // Усечённый при загрузке файл хуже отсутствующего: отвергаем сразу.
        if ($size < $expected) {
            fclose($h);

            return false;
        }

        return ['h' => $h, 'count' => $header['count']];
    }

    /**
     * @param resource $h
     * @return array{count: int, buildDate: int, sourceMonth: int}|null
     */
    private function readHeader($h, int $kind): ?array
    {
        $raw = fread($h, GeoFormat::HEADER_SIZE);

        return $raw === false ? null : GeoFormat::parseHeader($raw, $kind);
    }
}
