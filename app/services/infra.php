<?php
// Инфраструктура: БД, миграции, время, журнал, HTTP-ядро.
declare(strict_types=1);

use Iq\Container;
use Iq\Http\Kernel;
use Iq\Http\Router;
use Iq\Http\SecurityHeaders;
use Iq\Infra\Clock;
use Iq\Infra\Config;
use Iq\Infra\Database;
use Iq\Infra\Logger;
use Iq\Infra\Migrator;
use Iq\Infra\Modules;
use Iq\Infra\SystemClock;

return static function (Container $c): void {
    $c->set(Database::class, static fn (Container $c) => new Database($c->get(Config::class)->db));
    $c->set(Clock::class, static fn () => new SystemClock());
    $c->set(Logger::class, static fn (Container $c) => new Logger($c->get(Config::class)->path('app/var/log')));
    $c->set(Migrator::class, static fn (Container $c) => new Migrator(
        $c->get(Database::class),
        $c->get(Config::class)->path('app/migrations'),
        // Кэш версии схемы — свой для каждой базы: разработка и тесты не путают друг друга.
        $c->get(Config::class)->path('app/var/schema.' . $c->get(Config::class)->db['name'] . '.version'),
    ));
    $c->set(SecurityHeaders::class, static fn (Container $c) => new SecurityHeaders(
        str_starts_with($c->get(Config::class)->origin, 'https://'),
    ));
    $c->set(Router::class, static function (Container $c): Router {
        $router = new Router();
        Modules::routes(dirname(__DIR__) . '/routes', $router, $c);
        return $router;
    });
    $c->set(Kernel::class, static fn (Container $c) => new Kernel(
        $c->get(Router::class),
        Modules::middleware(dirname(__DIR__) . '/middleware.php', $c),
        $c->get(Logger::class),
        $c->get(SecurityHeaders::class),
    ));
};
