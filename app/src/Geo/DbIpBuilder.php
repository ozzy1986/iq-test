<?php

declare(strict_types=1);

namespace Iq\Geo;

use RuntimeException;

/**
 * Конвертер CSV DB-IP «City Lite» в компактные бинарные файлы (см. GeoFormat).
 * Потоковый: в памяти только таблица уникальных локаций и текущая сливаемая запись.
 * Вход считается недоверенными данными: разбирается только как CSV.
 */
final class DbIpBuilder
{
    /** @var array<string, int> */
    private array $locIndex = [];
    /** @var list<string> */
    private array $locations = [''];
    private int $rowsIn = 0;
    private int $rowsSkipped = 0;

    /**
     * @param string $source путь к .csv / .csv.gz (читается через compress.zlib://)
     * @return array{rowsIn: int, rowsSkipped: int, v4: int, v6: int, locations: int, bytes: int}
     */
    public function build(string $source, string $outDir, int $buildDate, int $sourceMonth): array
    {
        $this->locIndex = [];
        $this->locations = [''];
        $this->rowsIn = 0;
        $this->rowsSkipped = 0;

        if (!is_dir($outDir) && !mkdir($outDir, 0775, true) && !is_dir($outDir)) {
            throw new RuntimeException("Cannot create $outDir");
        }
        $in = fopen('compress.zlib://' . $source, 'rb');
        if ($in === false) {
            throw new RuntimeException("Cannot open $source");
        }
        $v4 = $this->openOut($outDir . '/' . GeoFormat::FILE_V4);
        $v6 = $this->openOut($outDir . '/' . GeoFormat::FILE_V6);
        $w4 = new RangeWriter($v4, 4);
        $w6 = new RangeWriter($v6, 16);

        while (($row = fgetcsv($in, 4096, ',', '"', '')) !== false) {
            if (count($row) < 6) {
                $this->rowsSkipped++;
                continue;
            }
            $start = @inet_pton((string) $row[0]);
            $end = @inet_pton((string) $row[1]);
            if ($start === false || $end === false || strlen($start) !== strlen($end) || $start > $end) {
                $this->rowsSkipped++;
                continue;
            }
            $this->rowsIn++;
            $loc = $this->locationId((string) $row[3], (string) $row[5]);
            if (strlen($start) === 4) {
                $w4->add($start, $end, $loc);
            } else {
                $w6->add($start, $end, $loc);
            }
        }
        fclose($in);
        if ($this->rowsIn === 0) {
            throw new RuntimeException('No valid rows in source');
        }
        $c4 = $w4->finish();
        $c6 = $w6->finish();
        $this->patchHeader($v4, GeoFormat::KIND_V4, $c4, $buildDate, $sourceMonth);
        $this->patchHeader($v6, GeoFormat::KIND_V6, $c6, $buildDate, $sourceMonth);
        fclose($v4);
        fclose($v6);
        $this->writeLocations($outDir . '/' . GeoFormat::FILE_LOC, $buildDate, $sourceMonth);

        $bytes = 0;
        foreach ([GeoFormat::FILE_V4, GeoFormat::FILE_V6, GeoFormat::FILE_LOC] as $f) {
            $bytes += (int) filesize($outDir . '/' . $f);
        }

        return [
            'rowsIn' => $this->rowsIn,
            'rowsSkipped' => $this->rowsSkipped,
            'v4' => $c4,
            'v6' => $c6,
            'locations' => count($this->locations),
            'bytes' => $bytes,
        ];
    }

    /** @return resource */
    private function openOut(string $path)
    {
        $h = fopen($path, 'w+b');
        if ($h === false) {
            throw new RuntimeException("Cannot write $path");
        }
        fwrite($h, str_repeat("\0", GeoFormat::HEADER_SIZE));

        return $h;
    }

    /** @param resource $h */
    private function patchHeader($h, int $kind, int $count, int $buildDate, int $sourceMonth): void
    {
        fseek($h, 0);
        fwrite($h, GeoFormat::header($kind, $count, $buildDate, $sourceMonth));
    }

    private function locationId(string $country, string $city): int
    {
        $country = strtoupper(trim($country));
        if ($country === 'ZZ' || preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            $country = '';
        }
        $city = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $city));
        // Невалидный UTF-8 не пускаем в базу: без города лучше, чем с битой строкой.
        if (!mb_check_encoding($city, 'UTF-8')) {
            $city = '';
        }
        $city = trim(mb_strcut($city, 0, GeoFormat::CITY_MAX_BYTES, 'UTF-8'));
        if ($country === '' && $city === '') {
            return 0;
        }
        $key = $country . "\t" . $city;
        if (!isset($this->locIndex[$key])) {
            $this->locIndex[$key] = count($this->locations);
            $this->locations[] = $key;
        }

        return $this->locIndex[$key];
    }

    private function writeLocations(string $path, int $buildDate, int $sourceMonth): void
    {
        $h = fopen($path, 'wb');
        if ($h === false) {
            throw new RuntimeException("Cannot write $path");
        }
        $count = count($this->locations);
        fwrite($h, GeoFormat::header(GeoFormat::KIND_LOC, $count, $buildDate, $sourceMonth));
        $offsets = '';
        $offset = 0;
        foreach ($this->locations as $s) {
            $offsets .= pack('N', $offset);
            $offset += strlen($s);
        }
        $offsets .= pack('N', $offset);
        fwrite($h, $offsets);
        foreach ($this->locations as $s) {
            fwrite($h, $s);
        }
        fclose($h);
    }
}
