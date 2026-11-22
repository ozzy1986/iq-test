<?php

declare(strict_types=1);

namespace Iq\Infra;

/**
 * Настройки приложения. Источник — app/config.php; переменные окружения IQ_* перекрывают его
 * (нужно для тестов: у каждого параллельного прогона своя база).
 */
final readonly class Config
{
    /** @param array{host: string, port: int, name: string, user: string, pass: string} $db */
    public function __construct(
        public string $env,
        public string $origin,
        public string $secret,
        public array $db,
        public string $root,
    ) {
        if (strlen($secret) < 32) {
            throw new \RuntimeException('config: secret должен быть не короче 32 символов');
        }
    }

    public static function load(string $root): self
    {
        $file = $root . '/app/config.php';
        /** @var array<string, mixed> $raw */
        $raw = is_file($file) ? require $file : [];
        /** @var array<string, mixed> $db */
        $db = is_array($raw['db'] ?? null) ? $raw['db'] : [];

        return new self(
            env: self::str('IQ_ENV', $raw['env'] ?? 'prod'),
            origin: self::str('IQ_ORIGIN', $raw['origin'] ?? ''),
            secret: self::str('IQ_SECRET', $raw['secret'] ?? ''),
            db: [
                'host' => self::str('IQ_DB_HOST', $db['host'] ?? '127.0.0.1'),
                'port' => (int) self::str('IQ_DB_PORT', $db['port'] ?? 3306),
                'name' => self::str('IQ_DB_NAME', $db['name'] ?? ''),
                'user' => self::str('IQ_DB_USER', $db['user'] ?? ''),
                'pass' => self::str('IQ_DB_PASS', $db['pass'] ?? ''),
            ],
            root: $root,
        );
    }

    public function isProd(): bool
    {
        return $this->env === 'prod';
    }

    public function path(string $relative): string
    {
        return $this->root . '/' . ltrim($relative, '/');
    }

    private static function str(string $env, mixed $fallback): string
    {
        $value = getenv($env);
        if ($value !== false && $value !== '') {
            return $value;
        }
        return is_scalar($fallback) ? (string) $fallback : '';
    }
}
