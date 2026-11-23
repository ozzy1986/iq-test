<?php

declare(strict_types=1);

namespace Iq\Analytics;

/** Пока базы городов нет: место неизвестно. */
final readonly class NullGeoLocator implements GeoLocator
{
    public function locate(string $ip): ?Geo
    {
        return null;
    }
}
