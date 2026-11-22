<?php
// HTML-страницы приложения. Шаблон собирает Vite в app/views/app.html; здесь он отдаётся
// с заголовками безопасности (статичный index.html получил бы их не всегда — его отдаёт nginx).
declare(strict_types=1);

use Iq\Http\Response;
use Iq\Http\SecurityHeaders;

/** @var Iq\Container $app */
$app = require dirname(__DIR__) . '/app/bootstrap.php';

$template = @file_get_contents(dirname(__DIR__) . '/app/views/app.html');
$response = $template === false
    ? new Response(503, 'Сайт обновляется. Обновите страницу через минуту.', ['Content-Type' => 'text/plain; charset=utf-8'])
    : new Response(200, $template, ['Content-Type' => 'text/html; charset=utf-8']);

$app->get(SecurityHeaders::class)->page($response)->send();
