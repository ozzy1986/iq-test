<?php
// Отдельный процесс для ConcurrentCheckoutEndpointTest: настоящий параллельный HTTP-запрос оплаты
// через ядро (маршрут, middleware, контроллер) со своим соединением к БД.
// Аргументы: session_id profile_id ip файл_журнала_списаний момент_старта(unix, float).
declare(strict_types=1);

use Iq\Billing\PaymentProvider;
use Iq\Container;
use Iq\Identity\ProfileCookie;
use Iq\Infra\Database;
use Iq\Tests\Integration\Billing\SlowRecordingProvider;
use Iq\Tests\TestApp;

$root = dirname(__DIR__, 4);
require $root . '/tests/bootstrap.php';
/** @var Container $c */
$c = require $root . '/app/bootstrap.php';

$args = is_array($_SERVER['argv'] ?? null) ? array_values(array_filter($_SERVER['argv'], 'is_string')) : [];
if (count($args) !== 6) {
    fwrite(STDERR, "usage: checkout_request_worker.php session profile ip log start_at\n");
    exit(2);
}
[, $session, $profile, $ip, $log, $startAt] = $args;

$c->instance(PaymentProvider::class, new SlowRecordingProvider($log, 300_000));
$c->get(Database::class)->pdo();  // соединение заранее, чтобы старт был действительно одновременным
// Браузер владельца прохождения: без его cookie оплата чужого прохождения — 404.
$cookies = [$c->get(ProfileCookie::class)->name() =>$c->get(ProfileCookie::class)->sign($profile)];

while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

$res = TestApp::call($c, 'POST', "/api/sessions/$session/checkout", ['email' => 'race@example.ru'], cookies: $cookies, ip: $ip);
$body = json_decode($res->body, true);
echo json_encode([
    'status' => $res->status,
    'access' => is_array($body) ? ($body['access'] ?? null) : null,
    'detail' => is_array($body) ? ($body['detail'] ?? null) : null,
], JSON_THROW_ON_ERROR);
