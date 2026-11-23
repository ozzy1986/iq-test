<?php

declare(strict_types=1);

namespace Iq\Analytics;

final readonly class Geo
{
    /** @param string|null $country ISO 3166-1 alpha-2, верхний регистр */
    public function __construct(
        public ?string $country = null,
        public ?string $city = null,
    ) {
    }
}
