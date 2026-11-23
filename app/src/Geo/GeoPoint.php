<?php

declare(strict_types=1);

namespace Iq\Geo;

/** Результат поиска по IP: страна (ISO2, верхний регистр) и город; любое поле может быть неизвестно. */
final readonly class GeoPoint
{
    public function __construct(
        public ?string $country,
        public ?string $city,
    ) {
    }
}
