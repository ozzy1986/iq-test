<?php
/**
 * Сводки для дашборда: воронка по дням/источникам/вариантам, отвал и время по вопросам (docs/analytics.md).
 * Запуск: php app/cron/rollup.php [--days=N]. По умолчанию пересчитываются сегодня и вчера (по Москве).
 * На хостинге — каждые 5 минут из cron.
 */
declare(strict_types=1);

use Iq\Infra\Logger;
use Iq\Infra\Migrator;
use Iq\Summary\Rollup;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

/** @var Iq\Container $app */
$app = require dirname(__DIR__) . '/bootstrap.php';

$days = Rollup::DEFAULT_DAYS;
$args = is_array($_SERVER['argv'] ?? null) ? array_slice($_SERVER['argv'], 1) : [];
foreach ($args as $arg) {
    $arg = is_string($arg) ? $arg : '';
    if (preg_match('/^--days=(\d{1,3})$/D', $arg, $m) !== 1 || (int) $m[1] < 1 || (int) $m[1] > Rollup::MAX_DAYS) {
        fwrite(STDERR, 'Использование: php rollup.php [--days=N], N от 1 до ' . Rollup::MAX_DAYS . "\n");
        exit(2);
    }
    $days = (int) $m[1];
}

try {
    $app->get(Migrator::class)->ensureUpToDate();
    $summary = $app->get(Rollup::class)->run($days);
} catch (Throwable $e) {
    $app->get(Logger::class)->error('rollup failed', ['error' => $e->getMessage(), 'class' => $e::class]);
    fwrite(STDERR, 'Ошибка пересчёта сводок: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($summary === null) {
    echo "пропущено: предыдущий пересчёт ещё идёт\n";
    exit(0);
}
$app->get(Logger::class)->info('rollup done', $summary);
echo 'дни: ' . implode(', ', $summary['days']) . ", строк воронки {$summary['funnel_rows']}, строк по вопросам {$summary['question_rows']}\n";
