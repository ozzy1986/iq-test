<?php
// HTTP: middleware и лимитер частоты.
declare(strict_types=1);

use Iq\Container;
use Iq\Http\Middleware\BodyLimit;
use Iq\Http\Middleware\FeatureGate;
use Iq\Http\Middleware\OriginCheck;
use Iq\Http\Middleware\RateLimit;
use Iq\Http\RateLimiter;
use Iq\Infra\Clock;
use Iq\Infra\Config;
use Iq\Infra\Database;

return static function (Container $c): void {
    $c->set(BodyLimit::class, static fn () => new BodyLimit());
    $c->set(FeatureGate::class, static fn (Container $c) => new FeatureGate($c->get(Config::class)));
    $c->set(OriginCheck::class, static fn (Container $c) => new OriginCheck($c->get(Config::class)));
    $c->set(RateLimiter::class, static fn (Container $c) => new RateLimiter(
        $c->get(Database::class),
        $c->get(Clock::class),
        $c->get(Config::class),
    ));
    $c->set(RateLimit::class, static fn (Container $c) => new RateLimit($c->get(RateLimiter::class)));
};
