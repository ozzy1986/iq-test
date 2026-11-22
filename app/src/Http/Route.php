<?php

declare(strict_types=1);

namespace Iq\Http;

final readonly class Route
{
    /** @param array<string, mixed> $options */
    public function __construct(
        public string $method,
        public string $pattern,
        public string $regex,
        public \Closure $handler,
        public array $options,
    ) {
    }
}
