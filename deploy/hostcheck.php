<?php
/**
 * Разовая проверка хостинга под IQ-тест (PHP + MySQL).
 * 1. Загрузите файл в корень сайта.
 * 2. Откройте https://<домен>/hostcheck.php?key=iq-check-7f3a
 * 3. Скопируйте весь текст страницы в чат.
 * 4. СРАЗУ удалите файл с хостинга.
 */
if (($_GET['key'] ?? '') !== 'iq-check-7f3a') { http_response_code(404); exit; }
header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex');

function row(string $k, $v): void { echo mb_str_pad($k, 34) . (is_bool($v) ? ($v ? 'да' : 'НЕТ') : $v) . "\n"; }
function port(string $host, int $port): string {
    $t = microtime(true);
    $fp = @fsockopen(($port === 465 ? 'ssl://' : '') . $host, $port, $errno, $err, 5);
    if (!$fp) return "НЕТ ($errno $err)";
    fclose($fp);
    return 'да, ' . round((microtime(true) - $t) * 1000) . ' мс';
}

echo "== PHP ==\n";
row('Версия', PHP_VERSION);
row('SAPI', PHP_SAPI);
row('ОС', php_uname('s') . ' ' . php_uname('r'));
foreach (['memory_limit', 'max_execution_time', 'post_max_size', 'upload_max_filesize', 'date.timezone', 'allow_url_fopen'] as $k)
    row($k, ini_get($k) ?: '(пусто)');
row('disable_functions', ini_get('disable_functions') ?: '(нет)');
row('OPcache', function_exists('opcache_get_status') && @opcache_get_status(false) ? 'включён' : 'нет');

echo "\n== Расширения ==\n";
foreach (['pdo_mysql', 'mysqli', 'mbstring', 'json', 'curl', 'openssl', 'gd', 'imagick', 'intl', 'sodium', 'zip', 'fileinfo', 'apcu', 'bcmath'] as $e)
    row($e, extension_loaded($e));
if (function_exists('gd_info')) {
    $g = gd_info();
    row('GD FreeType (текст в картинках)', !empty($g['FreeType Support']));
    row('GD PNG / JPEG / WebP', (!empty($g['PNG Support']) ? 'png ' : '') . (!empty($g['JPEG Support']) ? 'jpeg ' : '') . (!empty($g['WebP Support']) ? 'webp' : ''));
}
row('random_bytes', (function () { try { random_bytes(8); return true; } catch (Throwable) { return false; } })());
row('mail()', function_exists('mail'));

echo "\n== Запрос (как сервер видит посетителя) ==\n";
foreach (['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTPS', 'HTTP_X_FORWARDED_PROTO', 'SERVER_SOFTWARE', 'DOCUMENT_ROOT', 'HTTP_ACCEPT_LANGUAGE'] as $k)
    row($k, isset($_SERVER[$k]) ? (str_contains($k, 'ADDR') || str_contains($k, 'IP') || str_contains($k, 'FORWARDED_FOR') ? 'есть (значение скрыто)' : $_SERVER[$k]) : '(нет)');
row('PATH_INFO работает', isset($_SERVER['PATH_INFO']) ? 'да: ' . $_SERVER['PATH_INFO'] : '(откройте также /hostcheck.php/test?key=...)');

echo "\n== Исходящие соединения ==\n";
row('api.yookassa.ru:443', port('api.yookassa.ru', 443));
row('smtp.yandex.ru:465', port('smtp.yandex.ru', 465));
row('smtp.yandex.ru:587', port('smtp.yandex.ru', 587));
row('smtp.mail.ru:465', port('smtp.mail.ru', 465));
row('любой :25', port('smtp.yandex.ru', 25));
if (function_exists('curl_init')) {
    $c = curl_init('https://api.yookassa.ru/v3/me');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_NOBODY => true]);
    curl_exec($c);
    row('HTTPS через curl к ЮKassa', curl_errno($c) ? 'НЕТ: ' . curl_error($c) : 'да, HTTP ' . curl_getinfo($c, CURLINFO_HTTP_CODE) . ' (401 — это нормально)');
}

echo "\n== Файлы и процессы ==\n";
$dir = __DIR__ . '/.hostcheck-tmp';
row('Запись в папку сайта', @mkdir($dir) || is_dir($dir) ? (@file_put_contents("$dir/t", 'x') === 1 ? 'да' : 'НЕТ') : 'НЕТ');
@unlink("$dir/t"); @rmdir($dir);
row('Свободно на диске', ($f = @disk_free_space(__DIR__)) ? round($f / 1073741824, 1) . ' ГБ' : 'неизвестно');
row('PHP CLI для cron', function_exists('shell_exec') && ($p = @shell_exec('command -v php 2>/dev/null')) ? trim($p) : 'shell_exec недоступен (путь смотрим в панели)');

$t = microtime(true);
for ($i = 0, $x = 0.0; $i < 2_000_000; $i++) $x += sqrt($i) * log($i + 1);
row('Тест скорости CPU', round((microtime(true) - $t) * 1000) . ' мс (2 млн операций)');

echo "\nГотово. Удалите hostcheck.php с хостинга.\n";
