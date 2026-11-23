<?php

declare(strict_types=1);

namespace Iq\Share;

use DateTimeImmutable;

/** Всё, что о прохождении видно по ссылке «поделиться»: больше ничего наружу не уходит. */
final readonly class SharedResult
{
    public function __construct(
        public string $shareId,
        public int $iq,
        public int $percentile,
        public DateTimeImmutable $finishedAt,
    ) {
    }
}
