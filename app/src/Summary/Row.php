<?php

declare(strict_types=1);

namespace Iq\Summary;

/** Типизированное чтение полей строки результата: PDO отдаёт mixed, а сводкам нужны int и string. */
final class Row
{
    /** @param array<string, mixed> $row */
    public static function int(array $row, string $key): int
    {
        $value = $row[$key] ?? null;
        return match (true) {
            is_int($value) => $value,
            is_string($value) && preg_match('/^-?\d+$/D', $value) === 1 => (int) $value,
            is_float($value) => (int) $value,
            default => 0,
        };
    }

    /** @param array<string, mixed> $row */
    public static function intOrNull(array $row, string $key): ?int
    {
        return ($row[$key] ?? null) === null ? null : self::int($row, $key);
    }

    /** @param array<string, mixed> $row */
    public static function str(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }

    /** @param array<string, mixed> $row */
    public static function strOrNull(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;
        return is_string($value) ? $value : null;
    }
}
