<?php

declare(strict_types=1);

namespace Iq\Infra;

use DateTimeImmutable;

/** Источник времени. В коде — только через него, чтобы тесты могли «перематывать» время. */
interface Clock
{
    /** Текущее время в UTC. */
    public function now(): DateTimeImmutable;
}
