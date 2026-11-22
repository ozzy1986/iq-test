<?php
// Единственная точка входа API: /api/* направляется сюда из .htaccess.
declare(strict_types=1);

use Iq\Http\Kernel;
use Iq\Http\HttpError;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\SecurityHeaders;
use Iq\Infra\Logger;
use Iq\Infra\Migrator;

/** @var Iq\Container $app */
$app = require dirname(__DIR__) . '/app/bootstrap.php';

try {
    $app->get(Migrator::class)->ensureUpToDate();
} catch (Throwable $e) {
    $app->get(Logger::class)->error('migrate', ['error' => $e->getMessage()]);
    $app->get(SecurityHeaders::class)->api(Response::error(new HttpError(503, 'Сервис временно недоступен')))->send();
    return;
}

$app->get(Kernel::class)->handle(Request::fromGlobals())->send();
