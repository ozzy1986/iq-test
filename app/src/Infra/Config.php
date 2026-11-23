<?php

declare(strict_types=1);

namespace Iq\Infra;

/**
 * Настройки приложения. Источник — app/config.php; переменные окружения IQ_* перекрывают его
 * (нужно для тестов: у каждого параллельного прогона своя база).
 */
final readonly class Config
{
    private const array ENVS = ['prod', 'dev', 'test'];

    /** Ровно то, что выдаёт password_hash(…, PASSWORD_ARGON2ID): версия, параметры, соль и хэш в base64 без «=». */
    private const string ARGON2ID = '#^\$argon2id\$v=\d+\$m=\d+,t=\d+,p=\d+\$[A-Za-z0-9+/]{11,}\$[A-Za-z0-9+/]{16,}$#D';

    /** @param array{host: string, port: int, name: string, user: string, pass: string} $db */
    public function __construct(
        public string $env,
        public string $origin,
        public string $secret,
        public array $db,
        public string $root,
        /** Хэш пароля администратора (argon2id). null — вход в админку закрыт: пароля по умолчанию нет. */
        public ?string $adminPasswordHash = null,
    ) {
        if (!in_array($env, self::ENVS, true)) {
            // Опечатка («production») иначе тихо делала бы сайт «не prod» — с display_errors.
            throw new \RuntimeException('config: env должен быть одним из ' . implode(', ', self::ENVS));
        }
        // Только видимые ASCII-символы: заглушка из config.example.php (кириллица) длиннее 32 байт,
        // и без этой проверки забытая заглушка — публичный секрет подписи cookie.
        if (preg_match('/^[\x21-\x7e]{32,}$/D', $secret) !== 1) {
            throw new \RuntimeException('config: secret — не короче 32 видимых ASCII-символов (например, 64 hex)');
        }
        // Origin сравнивается с заголовком Origin побайтно: только схема, хост и порт, без пути и «/» в конце.
        if (preg_match('#^https?://[a-z0-9.-]+(:\d{1,5})?$#D', $origin) !== 1) {
            throw new \RuntimeException('config: origin — вида https://example.com, без пути');
        }
        if ($env === 'prod' && !str_starts_with($origin, 'https://')) {
            throw new \RuntimeException('config: origin боевого сайта — только https (иначе cookie без Secure и без HSTS)');
        }
        // Явная ошибка вместо «вход никогда не удаётся»: bcrypt, открытый пароль или хэш, испорченный
        // подстановкой «$v…» в двойных кавычках, иначе выглядели бы как неверный пароль.
        if ($adminPasswordHash !== null && preg_match(self::ARGON2ID, $adminPasswordHash) !== 1) {
            throw new \RuntimeException("config: admin.password_hash — хэш argon2id (\$argon2id\$…) в одинарных кавычках");
        }
    }

    public static function load(string $root): self
    {
        $file = $root . '/app/config.php';
        /** @var array<string, mixed> $raw */
        $raw = is_file($file) ? require $file : [];
        /** @var array<string, mixed> $db */
        $db = is_array($raw['db'] ?? null) ? $raw['db'] : [];
        $admin = $raw['admin'] ?? [];
        $hash = is_array($admin) ? ($admin['password_hash'] ?? null) : false;
        if ($hash !== null && !is_string($hash)) {
            throw new \RuntimeException("config: admin — вида ['password_hash' => '\$argon2id\$…']");
        }
        // Как и остальное, хэш можно задать окружением — нужно e2e-тестам админки (у них свой пароль, config.php не трогаем).
        $hash = self::str('IQ_ADMIN_PASSWORD_HASH', $hash);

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
            adminPasswordHash: $hash === '' ? null : $hash,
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
