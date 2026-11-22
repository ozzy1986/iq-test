<?php
// Оплата подписки и её отмена (docs/api.md).
declare(strict_types=1);

use Iq\Api\BillingController;
use Iq\Container;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Router;

return static function (Router $r, Container $c): void {
    // Контроллер берём из контейнера на каждый запрос: тест может подменить провайдера или часы между запросами.
    $r->post(
        '/api/sessions/{id}/checkout',
        static fn (Request $req): array|Response => $c->get(BillingController::class)->checkout($req),
        ['limit' => ['checkout', 10]],
    );
    $r->post(
        '/api/sessions/{id}/subscription/cancel',
        static fn (Request $req): array => $c->get(BillingController::class)->cancel($req),
    );
};
