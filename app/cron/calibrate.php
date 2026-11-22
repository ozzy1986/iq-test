<?php
/**
 * Калибровка сложности заданий. Запуск: php app/cron/calibrate.php [--min-seconds=N]
 * На хостинге — раз в сутки из cron.
 */
declare(strict_types=1);

use Iq\Infra\Logger;
use Iq\Infra\Migrator;
use Iq\Scoring\CalibrationJob;
use Iq\Scoring\Calibrator;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

/** @var Iq\Container $app */
$app = require dirname(__DIR__) . '/bootstrap.php';

try {
    $minSeconds = Calibrator::MIN_SECONDS;
    foreach (array_filter(array_slice(is_array($_SERVER["argv"] ?? null) ? $_SERVER["argv"] : [], 1), is_string(...)) as $arg) {
        if (preg_match('/^--min-seconds=(\d+)$/D', $arg, $m) !== 1) {
            throw new InvalidArgumentException("Неизвестный аргумент: $arg (допустимо: --min-seconds=N)");
        }
        $minSeconds = (int) $m[1];
    }

    $app->get(Migrator::class)->ensureUpToDate();
    $summary = $app->get(CalibrationJob::class)->run($minSeconds);
} catch (Throwable $e) {
    $app->get(Logger::class)->error('calibrate failed', ['error' => $e->getMessage(), 'class' => $e::class]);
    fwrite(STDERR, 'Ошибка калибровки: ' . $e->getMessage() . "\n");
    exit(1);
}

$app->get(Logger::class)->info('calibrate done', [
    'finished' => $summary['finished'],
    'counted' => $summary['counted'],
    'calibrated' => $summary['calibrated'],
]);
echo "прохождений: {$summary['finished']}, из них в расчёте: {$summary['counted']}, откалибровано типов: {$summary['calibrated']}\n";
ksort($summary['types']);
foreach ($summary['types'] as $kind => $row) {
    printf(
        "  %-28s n=%-6d решили %3d%%   сложность %+.1f → %+.2f\n",
        $kind,
        $row['responses'],
        round($row['pass_rate'] * 100),
        $row['prior'],
        $row['difficulty'],
    );
}
