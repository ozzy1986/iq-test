<?php
// Роутер для встроенного сервера PHP — повторяет правила public_html/.htaccess:
//   php -S 127.0.0.1:8130 -t public_html tools/dev-router.php
// /api/* → api.php; существующий файл в public_html → отдаётся как есть; нет файла в /assets/ → 404; всё остальное → index.php.
declare(strict_types=1);

$public = dirname(__DIR__) . '/public_html';
$path = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';

// Скрытые файлы (.htaccess и т. п.) — 403, как в .htaccess; иначе встроенный сервер отдал бы их как статику.
if (preg_match('#(^|/)\.(?!well-known/)#', $path) === 1) {
    http_response_code(403);
    return true;
}
if (str_starts_with($path, '/api/') || $path === '/api') {
    require $public . '/api.php';
    return true;
}
if ($path !== '/' && is_file($public . $path) && !str_ends_with($path, '.php')) {
    return false;
}
if (str_starts_with($path, '/assets/')) {
    http_response_code(404);
    return true;
}
require $public . '/index.php';
return true;
