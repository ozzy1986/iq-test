<?php
// Профиль посетителя: подписанная cookie и middleware, который кладёт его в запрос.
declare(strict_types=1);

use Iq\Container;
use Iq\Identity\IdentityMiddleware;
use Iq\Identity\ProfileCookie;
use Iq\Infra\Config;

return static function (Container $c): void {
    $c->set(ProfileCookie::class, static fn (Container $c) => new ProfileCookie(
        $c->get(Config::class)->secret,
        // Secure — по тому же правилу, что HSTS в SecurityHeaders: сайт работает по https.
        str_starts_with($c->get(Config::class)->origin, 'https://'),
    ));
    $c->set(IdentityMiddleware::class, static fn (Container $c) => new IdentityMiddleware($c->get(ProfileCookie::class)));
};
