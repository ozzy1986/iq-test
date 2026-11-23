<?php

declare(strict_types=1);

namespace Iq\Geo;

/**
 * Общий формат бинарных файлов базы (всё big-endian).
 *
 * Заголовок, 24 байта: magic "IQGE", версия u8, тип u8 (4 / 6 / 76 для локаций), 2 байта резерва,
 * число записей u32, дата сборки u32 (ГГГГММДД), месяц источника u32 (ГГГГММ), 4 байта резерва.
 * ipv4.bin: записи по 8 байт (u32 начало, u32 индекс локации). ipv6.bin: по 20 байт (16 байт начала + u32).
 * locations.bin: u32 смещения (count + 1 штук) и затем блоб строк «CC\tГород»; индекс 0 — «неизвестно».
 * Запись действует от своего начала до начала следующей; первая запись всегда начинается с нуля,
 * поэтому поиск «последняя запись с start <= ip» всегда находит ответ.
 */
final class GeoFormat
{
    public const MAGIC = 'IQGE';
    public const VERSION = 1;
    public const KIND_V4 = 4;
    public const KIND_V6 = 6;
    public const KIND_LOC = 76;
    public const HEADER_SIZE = 24;
    public const V4_RECORD = 8;
    public const V6_RECORD = 20;
    public const FILE_V4 = 'ipv4.bin';
    public const FILE_V6 = 'ipv6.bin';
    public const FILE_LOC = 'locations.bin';
    public const CITY_MAX_BYTES = 64;

    private function __construct()
    {
    }

    public static function header(int $kind, int $count, int $buildDate, int $sourceMonth): string
    {
        return self::MAGIC . pack('CCnNNNN', self::VERSION, $kind, 0, $count, $buildDate, $sourceMonth, 0);
    }

    /**
     * @return array{count: int, buildDate: int, sourceMonth: int}|null null, если заголовок не наш
     */
    public static function parseHeader(string $raw, int $kind): ?array
    {
        if (strlen($raw) !== self::HEADER_SIZE || !str_starts_with($raw, self::MAGIC)) {
            return null;
        }
        $h = unpack('Cversion/Ckind/nreserved/Ncount/NbuildDate/NsourceMonth', $raw, 4);
        if (
            $h === false
            || $h['version'] !== self::VERSION
            || $h['kind'] !== $kind
            || !is_int($h['count'])
            || !is_int($h['buildDate'])
            || !is_int($h['sourceMonth'])
        ) {
            return null;
        }

        return ['count' => $h['count'], 'buildDate' => $h['buildDate'], 'sourceMonth' => $h['sourceMonth']];
    }
}
