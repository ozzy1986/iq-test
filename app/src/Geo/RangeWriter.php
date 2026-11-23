<?php

declare(strict_types=1);

namespace Iq\Geo;

use RuntimeException;

/**
 * Пишет отсортированные диапазоны как записи «начало + локация»: сливает соседние диапазоны
 * с одной локацией и явно вставляет «неизвестно» (0) в пропуски. Адреса — бинарные строки (4 или 16 байт).
 *
 * @internal
 */
final class RangeWriter
{
    private ?string $pendingStart = null;
    private int $pendingLoc = 0;
    private ?string $lastEnd = null;
    private int $count = 0;
    private readonly string $max;
    private readonly string $zero;

    /** @param resource $out */
    public function __construct(private $out, int $width)
    {
        $this->max = str_repeat("\xFF", $width);
        $this->zero = str_repeat("\0", $width);
    }

    public function add(string $start, string $end, int $loc): void
    {
        if ($this->lastEnd === null) {
            if ($start !== $this->zero) {
                $this->open($this->zero, 0);
            }
        } else {
            if ($start <= $this->lastEnd) {
                throw new RuntimeException('Source is not sorted or ranges overlap');
            }
            $next = self::increment($this->lastEnd);
            if ($start !== $next) {
                $this->open($next, 0);
            }
        }
        $this->open($start, $loc);
        $this->lastEnd = $end;
    }

    /** Возвращает число записей. */
    public function finish(): int
    {
        if ($this->lastEnd === null) {
            $this->open($this->zero, 0);
        } elseif ($this->lastEnd !== $this->max) {
            $this->open(self::increment($this->lastEnd), 0);
        }
        $this->flush();

        return $this->count;
    }

    private function open(string $start, int $loc): void
    {
        if ($this->pendingStart !== null && $this->pendingLoc === $loc) {
            return; // та же локация, продолжение предыдущей записи
        }
        $this->flush();
        $this->pendingStart = $start;
        $this->pendingLoc = $loc;
    }

    private function flush(): void
    {
        if ($this->pendingStart === null) {
            return;
        }
        if (fwrite($this->out, $this->pendingStart . pack('N', $this->pendingLoc)) === false) {
            throw new RuntimeException('Write failed');
        }
        $this->count++;
        $this->pendingStart = null;
    }

    private static function increment(string $a): string
    {
        for ($i = strlen($a) - 1; $i >= 0; $i--) {
            if ($a[$i] !== "\xFF") {
                $a[$i] = chr((ord($a[$i]) + 1) & 0xFF);

                return $a;
            }
            $a[$i] = "\0";
        }

        return $a;
    }
}
