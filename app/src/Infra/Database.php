<?php

declare(strict_types=1);

namespace Iq\Infra;

use PDO;
use PDOStatement;
use Throwable;

/**
 * Тонкая обёртка над PDO: только подготовленные запросы, UTC, исключения на ошибках.
 * Соединение открывается лениво — запросы, которым БД не нужна, её не трогают.
 */
final class Database
{
    private ?PDO $pdo = null;
    private int $depth = 0;

    /** @param array{host: string, port: int, name: string, user: string, pass: string} $cfg */
    public function __construct(private readonly array $cfg)
    {
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $this->cfg['host'], $this->cfg['port'], $this->cfg['name']);
            $this->pdo = new PDO($dsn, $this->cfg['user'], $this->cfg['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            $this->pdo->exec("SET time_zone = '+00:00'");
        }
        return $this->pdo;
    }

    /** @param array<string|int, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue(is_int($key) ? $key + 1 : $key, $value, match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
        $stmt->execute();
        return $stmt;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return array<string, mixed>|null
     */
    public function one(string $sql, array $params = []): ?array
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> */
        return $this->run($sql, $params)->fetchAll();
    }

    /**
     * Имя для GET_LOCK. Такие имена общие для всего сервера MySQL — на виртуальном хостинге это и
     * соседние сайты, и другие копии приложения (тестовая база рядом с боевой). Приставка из имени базы
     * разводит их: «iq:» + 8 hex-символов sha1(имя базы) + «:» + $name.
     *
     * @throws \LengthException если имя длиннее 64 символов (предел MySQL)
     */
    public function lockName(string $name): string
    {
        $full = 'iq:' . substr(sha1($this->cfg['name']), 0, 8) . ':' . $name;
        if (strlen($full) > 64) {
            throw new \LengthException("Имя блокировки длиннее 64 символов: $full");
        }
        return $full;
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * Выполняет $work в транзакции. Вложенные вызовы идут в рамках внешней транзакции.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        $pdo = $this->pdo();
        if ($this->depth++ === 0) {
            $pdo->beginTransaction();
        }
        try {
            $result = $work();
            if (--$this->depth === 0) {
                $pdo->commit();
            }
            return $result;
        } catch (Throwable $e) {
            if (--$this->depth === 0 && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
