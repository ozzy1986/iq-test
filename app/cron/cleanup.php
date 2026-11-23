<?php
/**
 * Уборка: брошенные прохождения, старые прохождения без платежей, устаревшие счётчики лимитов, сырая аналитика старше 180 дней.
 * Запуск: php app/cron/cleanup.php. На хостинге — раз в сутки из cron.
 */
declare(strict_types=1);

use Iq\Infra\Logger;
use Iq\Infra\Migrator;
use Iq\Maintenance\Cleanup;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

/** @var Iq\Container $app */
$app = require dirname(__DIR__) . '/bootstrap.php';

try {
    $app->get(Migrator::class)->ensureUpToDate();
    $summary = $app->get(Cleanup::class)->run();
} catch (Throwable $e) {
    $app->get(Logger::class)->error('cleanup failed', ['error' => $e->getMessage(), 'class' => $e::class]);
    fwrite(STDERR, 'Ошибка уборки: ' . $e->getMessage() . "\n");
    exit(1);
}

$app->get(Logger::class)->info('cleanup done', $summary);
echo "удалено: начатых прохождений {$summary['started']}, законченных {$summary['finished']}, строк лимитов {$summary['rate_limits']}, "
    . "событий аналитики {$summary['analytics_events']}, визитов {$summary['visits']}\n";
