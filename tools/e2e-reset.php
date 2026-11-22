<?php
// Пересоздаёт базу для e2e-тестов (имя — из IQ_DB_NAME, только iq_e2e*). Запускает Playwright перед сервером.
declare(strict_types=1);

require dirname(__DIR__) . '/app/vendor/autoload.php';

$config = Iq\Infra\Config::load(dirname(__DIR__));
$name = $config->db['name'];
if (preg_match('/^iq_e2e\w*$/D', $name) !== 1) {
    fwrite(STDERR, "e2e-reset: отказ — база «{$name}» не похожа на iq_e2e*\n");
    exit(1);
}
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config->db['host'], $config->db['port']),
    $config->db['user'],
    $config->db['pass'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);
$pdo->exec("DROP DATABASE IF EXISTS `$name`");
$pdo->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
@unlink($config->path("app/var/schema.$name.version"));
echo "e2e-reset: $name пересоздана\n";
