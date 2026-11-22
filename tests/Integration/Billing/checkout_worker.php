<?php
// Отдельный процесс для ConcurrentCheckoutTest: настоящий параллельный запрос со своим соединением к БД.
// Аргументы: session_id profile_id idempotency_key файл_журнала_списаний момент_старта(unix, float).
declare(strict_types=1);

use Iq\Billing\Billing;
use Iq\Billing\PaymentProvider;
use Iq\Container;
use Iq\Infra\Database;
use Iq\Tests\Integration\Billing\SlowRecordingProvider;

$root = dirname(__DIR__, 3);
require $root . '/tests/bootstrap.php';
/** @var Container $c */
$c = require $root . '/app/bootstrap.php';

$args = is_array($_SERVER['argv'] ?? null) ? array_values(array_filter($_SERVER['argv'], 'is_string')) : [];
if (count($args) !== 6) {
    fwrite(STDERR, "usage: checkout_worker.php session profile key log start_at\n");
    exit(2);
}
[, $session, $profile, $key, $log, $startAt] = $args;

$c->instance(PaymentProvider::class, new SlowRecordingProvider($log, 300_000));
// Почта — своя у каждого профиля: один пробный на почту, а тест про разные профили, а не про почту.
$billing = $c->get(Billing::class);
$c->get(Database::class)->pdo();  // соединение открываем заранее, чтобы старт был действительно одновременным

// Все процессы ждут общего момента старта: загрузка PHP занимает разное время.
while (microtime(true) < (float) $startAt) {
    usleep(1000);
}

try {
    $result = $billing->checkout($session, $profile, 'race-' . substr($profile, 0, 8) . '@example.ru', $key);
    echo json_encode(['charged' => $result->charged], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    echo json_encode(['error' => $e::class . ': ' . $e->getMessage()], JSON_THROW_ON_ERROR);
    exit(1);
}
