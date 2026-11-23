<?php
declare(strict_types=1);

use Iq\Api\AdminAuthController;
use Iq\Container;
use Iq\Http\Request;
use Iq\Http\Router;

// Всё под /api/admin/ закрыто AdminGuard по умолчанию; вход — единственный открытый маршрут (явно 'admin' => false).
// Лимит входа — до проверки пароля: 5 в минуту и 20 в сутки на адрес (корзины до 16 символов).
return static function (Router $r, Container $c): void {
    $r->post('/api/admin/login', static fn (Request $q) => $c->get(AdminAuthController::class)->login($q), [
        'admin' => false,
        'limit' => [['admin_login', 5], ['admin_login_day', 20, 86400]],
    ]);
    $r->post('/api/admin/logout', static fn (Request $q) => $c->get(AdminAuthController::class)->logout($q));
    $r->get('/api/admin/me', static fn (Request $q) => $c->get(AdminAuthController::class)->me($q));
};
