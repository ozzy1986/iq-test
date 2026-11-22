<?php
declare(strict_types=1);

use Iq\Api\EventController;
use Iq\Container;
use Iq\Http\Request;
use Iq\Http\Router;

return static function (Router $r, Container $c): void {
    $r->post('/api/events', static fn (Request $q) => $c->get(EventController::class)->record($q), ['limit' => ['events', 60]]);
};
