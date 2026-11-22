<?php

declare(strict_types=1);

namespace Iq\Tests;

use Iq\Container;
use Iq\Http\Kernel;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Infra\Config;
use Iq\Infra\Database;
use Iq\Infra\Migrator;

/**
 * Приложение для интеграционных тестов: своя база (IQ_DB_NAME), каждая сборка — с чистыми таблицами.
 * База создаётся, если её нет, и пересоздаётся при первом использовании в процессе.
 */
final class TestApp
{
    private static bool $prepared = false;

    public static function boot(): Container
    {
        $root = dirname(__DIR__);
        // Контейнер прошлого теста держит соединение с БД, а маршруты ссылаются на контейнер — это цикл,
        // и без явной сборки соединения копятся до лимита max_user_connections.
        gc_collect_cycles();
        if (!self::$prepared) {
            self::recreateDatabase(Config::load($root));
            self::$prepared = true;
        }
        /** @var Container $c */
        $c = require $root . '/app/bootstrap.php';
        $c->get(Migrator::class)->ensureUpToDate();
        self::truncate($c->get(Database::class));
        return $c;
    }

    /**
     * Запрос к API, как его прислал бы браузер с нашего сайта.
     *
     * @param array<string, mixed>|null $json
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    public static function call(Container $c, string $method, string $path, ?array $json = null, array $headers = [], array $cookies = [], string $ip = '203.0.113.7'): Response
    {
        $body = $json === null ? '' : json_encode($json, JSON_THROW_ON_ERROR);
        $headers = array_change_key_case($headers) + [
            'origin' => $c->get(Config::class)->origin,
            'content-type' => 'application/json',
            'content-length' => (string) strlen($body),
        ];
        return $c->get(Kernel::class)->handle(new Request(strtoupper($method), $path, $headers, $body, cookies: $cookies, ip: $ip));
    }

    /** @return array<string, mixed> */
    public static function json(Response $response): array
    {
        /** @var array<string, mixed> */
        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function recreateDatabase(Config $config): void
    {
        $name = $config->db['name'];
        if (preg_match('/^iq_(test|e2e)\w*$/D', $name) !== 1) {
            throw new \RuntimeException("Тесты работают только с базами iq_test*/iq_e2e*, а не «{$name}»");
        }
        $pdo = new \PDO(
            sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $config->db['host'], $config->db['port']),
            $config->db['user'],
            $config->db['pass'],
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $pdo->exec("DROP DATABASE IF EXISTS `$name`");
        $pdo->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
        @unlink($config->path("app/var/schema.$name.version"));
    }

    private static function truncate(Database $db): void
    {
        // DELETE, а не TRUNCATE: на маленьких таблицах в разы быстрее (TRUNCATE пересоздаёт файл таблицы).
        $db->run('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->all("SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name <> 'schema_migrations'") as $row) {
            if (is_string($row['t'])) {
                $db->run("DELETE FROM `{$row['t']}`");
            }
        }
        $db->run('SET FOREIGN_KEY_CHECKS = 1');
    }
}
