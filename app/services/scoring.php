<?php
// Оценка и калибровка сложности.
declare(strict_types=1);

use Iq\Container;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Scoring\CalibrationJob;
use Iq\Scoring\CalibrationRepository;

return static function (Container $c): void {
    $c->set(CalibrationRepository::class, static fn (Container $c) => new CalibrationRepository($c->get(Database::class)));
    $c->set(CalibrationJob::class, static fn (Container $c) => new CalibrationJob(
        $c->get(Database::class),
        $c->get(CalibrationRepository::class),
        $c->get(Clock::class),
    ));
};
