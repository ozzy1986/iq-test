<?php
// Отчёты админки (4.8). Все маршруты под /api/admin/ закрыты AdminGuard по умолчанию; только чтение.
declare(strict_types=1);

use Iq\Api\AdminDashboardController;
use Iq\Container;
use Iq\Http\Request;
use Iq\Http\Router;

return static function (Router $r, Container $c): void {
    $r->get('/api/admin/summary', static fn (Request $q) => $c->get(AdminDashboardController::class)->summary($q));
    $r->get('/api/admin/sources', static fn (Request $q) => $c->get(AdminDashboardController::class)->sources($q));
    $r->get('/api/admin/experiments', static fn (Request $q) => $c->get(AdminDashboardController::class)->experiments($q));
    $r->get('/api/admin/questions', static fn (Request $q) => $c->get(AdminDashboardController::class)->questions($q));
    $r->get('/api/admin/recent', static fn () => $c->get(AdminDashboardController::class)->recent());
    $r->get('/api/admin/visitor/{id}', static fn (Request $q) => $c->get(AdminDashboardController::class)->visitor($q));
};
