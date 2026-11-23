<?php
// Приём событий трекера (docs/analytics.md, §3).
declare(strict_types=1);

use Iq\Api\CollectController;
use Iq\Container;
use Iq\Http\Request;
use Iq\Http\Router;

return static function (Router $r, Container $c): void {
    // Пачка до 50 событий не помещается в общие 4 КБ — у этого маршрута свой предел тела.
    $r->post(
        '/api/collect',
        static fn (Request $q) => $c->get(CollectController::class)->collect($q),
        ['limit' => ['collect', 30], 'max_body' => 16384],
    );
};
