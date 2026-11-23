<?php
// HTML-страницы приложения: шаблон Vite + заголовки безопасности + cookie посетителя + варианты A/B.
// Вся логика — в Iq\Page\PageController (статичный index.html получил бы заголовки не всегда — его отдаёт nginx).
declare(strict_types=1);

use Iq\Http\Request;
use Iq\Infra\Logger;
use Iq\Infra\Migrator;
use Iq\Page\PageController;

/** @var Iq\Container $app */
$app = require dirname(__DIR__) . '/app/bootstrap.php';

try {
    // Первая загрузка после выкладки может прийти раньше любого запроса к API: таблица экспериментов нужна уже здесь.
    $app->get(Migrator::class)->ensureUpToDate();
} catch (Throwable $e) {
    // Страница важнее статистики: без схемы варианты считаются по хэшу без записи (PageController).
    $app->get(Logger::class)->error('migrate', ['error' => $e->getMessage()]);
}

$app->get(PageController::class)->handle(Request::fromGlobals())->send();
