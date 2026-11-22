<?php
// Уборка устаревших данных (cron/cleanup.php).
declare(strict_types=1);

use Iq\Container;
use Iq\Http\RateLimiter;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Maintenance\Cleanup;

return static function (Container $c): void {
    $c->set(Cleanup::class, static fn (Container $c) => new Cleanup(
        $c->get(Database::class),
        $c->get(Clock::class),
        $c->get(RateLimiter::class),
    ));
};
