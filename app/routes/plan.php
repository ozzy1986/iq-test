<?php
declare(strict_types=1);

use Iq\Billing\Plan;
use Iq\Container;
use Iq\Http\Router;
use Iq\Test\Categories;

return static function (Router $r, Container $c): void {
    $r->get('/api/plan', static fn (): array => [
        'plan' => Plan::toArray(),
        'questions' => Categories::TOTAL,
        'minutes' => Categories::MINUTES,
    ]);
};
