<?php
// Контроллеры HTTP-API: тонкая обвязка над доменными сервисами.
declare(strict_types=1);

use Iq\Analytics\EventLog;
use Iq\Analytics\QuestionTimings;
use Iq\Analytics\VisitorCookie;
use Iq\Api\EventController;
use Iq\Api\ResultController;
use Iq\Api\SessionController;
use Iq\Billing\AccessPolicy;
use Iq\Container;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Scoring\CalibrationRepository;
use Iq\Test\FirstQuestionToken;
use Iq\Test\SessionLookup;
use Iq\Test\SessionView;
use Iq\Test\TestSessionRepository;

return static function (Container $c): void {
    $c->set(SessionController::class, static fn (Container $c) => new SessionController(
        $c->get(Database::class),
        $c->get(TestSessionRepository::class),
        $c->get(SessionLookup::class),
        $c->get(SessionView::class),
        $c->get(AccessPolicy::class),
        $c->get(EventLog::class),
        $c->get(CalibrationRepository::class),
        $c->get(Clock::class),
        $c->get(VisitorCookie::class),
        $c->get(QuestionTimings::class),
        $c->get(FirstQuestionToken::class),
    ));
    $c->set(ResultController::class, static fn (Container $c) => new ResultController(
        $c->get(SessionLookup::class),
        $c->get(TestSessionRepository::class),
        $c->get(AccessPolicy::class),
        $c->get(EventLog::class),
    ));
    $c->set(EventController::class, static fn (Container $c) => new EventController($c->get(EventLog::class), $c->get(SessionLookup::class)));
};
