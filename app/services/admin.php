<?php
// Админка: вход по паролю, серверные сессии, защита маршрутов /api/admin/*, журнал действий.
declare(strict_types=1);

use Iq\Admin\AdminCookie;
use Iq\Admin\AdminGuard;
use Iq\Admin\AdminLog;
use Iq\Admin\AdminSessions;
use Iq\Admin\NativePasswordVerifier;
use Iq\Admin\PasswordVerifier;
use Iq\Api\AdminAuthController;
use Iq\Container;
use Iq\Infra\Clock;
use Iq\Infra\Config;
use Iq\Infra\Database;

return static function (Container $c): void {
    $c->set(PasswordVerifier::class, static fn () => new NativePasswordVerifier());
    // Secure и префикс __Host- — по тому же правилу, что у cookie профиля и HSTS: сайт работает по https.
    $c->set(AdminCookie::class, static fn (Container $c) => new AdminCookie(
        str_starts_with($c->get(Config::class)->origin, 'https://'),
    ));
    $c->set(AdminSessions::class, static fn (Container $c) => new AdminSessions(
        $c->get(Database::class),
        $c->get(Clock::class),
        $c->get(Config::class)->secret,
    ));
    $c->set(AdminLog::class, static fn (Container $c) => new AdminLog($c->get(Database::class), $c->get(Clock::class)));
    $c->set(AdminGuard::class, static fn (Container $c) => new AdminGuard($c->get(AdminSessions::class), $c->get(AdminCookie::class)));
    $c->set(AdminAuthController::class, static fn (Container $c) => new AdminAuthController(
        $c->get(Config::class),
        $c->get(PasswordVerifier::class),
        $c->get(AdminSessions::class),
        $c->get(AdminCookie::class),
        $c->get(AdminLog::class),
    ));
};
