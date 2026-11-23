<?php

declare(strict_types=1);

namespace Iq\Analytics;

/**
 * Страна и город по IP. Вызывается один раз на визит, при его создании; сам IP после этого
 * нигде не сохраняется. Реализация с базой городов — задача 4.4, пока NullGeoLocator.
 */
interface GeoLocator
{
    public function locate(string $ip): ?Geo;
}
