<?php
/**
 * Доводит зависшие платежи: pending старше N минут (по умолчанию 10) — запрос оплаты упал между
 * списанием и подтверждением. Исход спрашивается у провайдера по ключу идемпотентности (Billing::reconcile).
 * Запуск: php app/cron/reconcile.php [--older-than=N]
 * На хостинге — каждые 10 минут:
 *   0,10,20,30,40,50 * * * * /opt/php8.5/bin/php /home/c/cv55478/iq.ozzy1986.com/app/cron/reconcile.php
 */
declare(strict_types=1);

use Iq\Billing\Billing;
use Iq\Infra\Logger;
use Iq\Infra\Migrator;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

/** @var Iq\Container $app */
$app = require dirname(__DIR__) . '/bootstrap.php';

try {
    $olderThan = 10;
    foreach (array_filter(array_slice(is_array($_SERVER["argv"] ?? null) ? $_SERVER["argv"] : [], 1), is_string(...)) as $arg) {
        if (preg_match('/^--older-than=(\d+)$/D', $arg, $m) !== 1) {
            throw new InvalidArgumentException("Неизвестный аргумент: $arg (допустимо: --older-than=N)");
        }
        $olderThan = (int) $m[1];
    }

    $app->get(Migrator::class)->ensureUpToDate();
    $summary = $app->get(Billing::class)->reconcile($olderThan);
} catch (Throwable $e) {
    $app->get(Logger::class)->error('reconcile failed', ['error' => $e->getMessage(), 'class' => $e::class]);
    fwrite(STDERR, 'Ошибка сверки платежей: ' . $e->getMessage() . "\n");
    exit(1);
}

$context = $summary;
unset($context['errors']);
$app->get(Logger::class)->info('reconcile done', $context);
foreach ($summary['errors'] as $error) {
    $app->get(Logger::class)->error('reconcile payment failed', ['error' => $error]);
    fwrite(STDERR, "$error\n");
}
echo "проверено: {$summary['checked']}, подтверждено: {$summary['succeeded']}, отказ: {$summary['failed']}, "
    . "отменено: {$summary['canceled']}, пропущено: {$summary['skipped']}, ошибок: " . count($summary['errors']) . "\n";
exit($summary['errors'] === [] ? 0 : 1);
