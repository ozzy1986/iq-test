<?php
// Прохождения теста: хранение, журнал воронки и публичное представление состояния.
declare(strict_types=1);

use Iq\Analytics\EventLog;
use Iq\Billing\AccessPolicy;
use Iq\Container;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Test\SessionLookup;
use Iq\Test\SessionView;
use Iq\Test\TestSessionRepository;

return static function (Container $c): void {
    $c->set(TestSessionRepository::class, static fn (Container $c) => new TestSessionRepository($c->get(Database::class)));
    $c->set(SessionLookup::class, static fn (Container $c) => new SessionLookup($c->get(TestSessionRepository::class)));
    $c->set(EventLog::class, static fn (Container $c) => new EventLog($c->get(Database::class), $c->get(Clock::class)));
    $c->set(SessionView::class, static fn (Container $c) => new SessionView($c->get(AccessPolicy::class)));
};
