<?php
// Эндпоинты оплаты и отмены подписки.
declare(strict_types=1);

use Iq\Analytics\EventLog;
use Iq\Api\BillingController;
use Iq\Billing\Billing;
use Iq\Container;
use Iq\Test\SessionLookup;
use Iq\Test\SessionView;

return static function (Container $c): void {
    $c->set(BillingController::class, static fn (Container $c) => new BillingController(
        $c->get(Billing::class),
        $c->get(SessionLookup::class),
        $c->get(SessionView::class),
        $c->get(EventLog::class),
    ));
};
