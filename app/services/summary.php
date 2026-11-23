<?php
// Сводки (4.6, cron/rollup.php) и чтение их дашбордом (4.8).
declare(strict_types=1);

use Iq\Api\AdminDashboardController;
use Iq\Container;
use Iq\Experiments\Registry;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Summary\Dashboard;
use Iq\Summary\FunnelRollup;
use Iq\Summary\QuestionRollup;
use Iq\Summary\Rollup;
use Iq\Summary\VisitorTimeline;

return static function (Container $c): void {
    $c->set(FunnelRollup::class, static fn (Container $c) => new FunnelRollup($c->get(Database::class)));
    $c->set(QuestionRollup::class, static fn (Container $c) => new QuestionRollup($c->get(Database::class)));
    $c->set(Rollup::class, static fn (Container $c) => new Rollup(
        $c->get(Database::class),
        $c->get(Clock::class),
        $c->get(FunnelRollup::class),
        $c->get(QuestionRollup::class),
    ));
    $c->set(Dashboard::class, static fn (Container $c) => new Dashboard($c->get(Database::class), $c->get(Registry::class)));
    $c->set(VisitorTimeline::class, static fn (Container $c) => new VisitorTimeline($c->get(Database::class)));
    $c->set(AdminDashboardController::class, static fn (Container $c) => new AdminDashboardController(
        $c->get(Dashboard::class),
        $c->get(VisitorTimeline::class),
        $c->get(Clock::class),
    ));
};
