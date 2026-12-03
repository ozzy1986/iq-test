<?php

declare(strict_types=1);

namespace Iq\Infra;

/**
 * Настройки приложения. Источник — app/config.php; переменные окружения IQ_* перекрывают его
 * (нужно для тестов: у каждого параллельного прогона своя база).
 *
 * @phpstan-type Mail array{host: string, port: int, user: string, pass: string, from: string, from_name: string}
 * @phpstan-type Telegram array{bot_token: string, bot_username: string, webhook_secret: string}
 */
final readonly class Config
{
    private const array ENVS = ['prod', 'dev', 'test'];

    /**
     * Флаги функций клуба (docs/PLAN-SUBSCRIPTION.md, §3.6). Код фазы загружается на сервер заранее и включается
     * одной строкой конфига после проверки. В dev и test всё включено, в prod — выключено, пока не включат явно.
     */
    public const array FEATURES = ['club', 'email', 'telegram', 'duels', 'weekly', 'tests', 'renewal', 'family', 'prep'];

    /** Без ключей включённая функция на боевом сайте упала бы на первом письме или вебхуке. */
    private const array FEATURE_NEEDS = ['email' => 'mail', 'telegram' => 'telegram'];

    /** @var array<string, bool> все флаги из FEATURES */
    public array $features;
    /** @var Mail|null SMTP для писем; null — писем нет (в dev и test их подменяет ArrayMailer) */
    public ?array $mail;
    /** @var Telegram|null бот; null — бота нет */
    public ?array $telegram;

    /** Ровно то, что выдаёт password_hash(…, PASSWORD_ARGON2ID): версия, параметры, соль и хэш в base64 без «=». */
    private const string ARGON2ID = '#^\$argon2id\$v=\d+\$m=\d+,t=\d+,p=\d+\$[A-Za-z0-9+/]{11,}\$[A-Za-z0-9+/]{16,}$#D';

    /**
     * @param array{host: string, port: int, name: string, user: string, pass: string} $db
     * @param array<string, bool>|null $features названные флаги; остальные — по умолчанию окружения
     * @param array<string, mixed>|null $mail ключи SMTP (формат проверяется здесь)
     * @param array<string, mixed>|null $telegram ключи бота (формат проверяется здесь)
     */
    public function __construct(
        public string $env,
        public string $origin,
        public string $secret,
        public array $db,
        public string $root,
        /** Хэш пароля администратора (argon2id). null — вход в админку закрыт: пароля по умолчанию нет. */
        public ?string $adminPasswordHash = null,
        ?array $features = null,
        ?array $mail = null,
        ?array $telegram = null,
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
        $this->features = self::resolveFeatures($env, $features ?? []);
        $this->mail = $mail === null ? null : self::checkMail($mail);
        $this->telegram = $telegram === null ? null : self::checkTelegram($telegram);
        if ($env === 'prod') {
            foreach (self::FEATURE_NEEDS as $flag => $section) {
                if ($this->features[$flag] && ($section === 'mail' ? $this->mail : $this->telegram) === null) {
                    throw new \RuntimeException("config: $section — нужен, раз включён флаг features.$flag");
                }
            }
        }
    }

    /** Включена ли функция. Неизвестное имя — ошибка программиста (опечатка тихо выключила бы функцию). */
    public function enabled(string $flag): bool
    {
        return $this->features[$flag] ?? throw new \LogicException("Нет такого флага функции: $flag");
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
        $env = self::str('IQ_ENV', $raw['env'] ?? 'prod');

        return new self(
            env: $env,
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
            features: self::featuresFrom($raw['features'] ?? []),
            mail: self::section($raw, 'mail'),
            telegram: self::section($raw, 'telegram'),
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

    /**
     * Флаги из config.php (только названные) или из окружения IQ_FEATURES=club,telegram — тогда список полный:
     * включены ровно названные (IQ_FEATURES=none — все выключены). Окружение нужно e2e-тестам и проверкам на сервере.
     *
     * @return array<string, bool>
     */
    private static function featuresFrom(mixed $fromFile): array
    {
        $list = getenv('IQ_FEATURES');
        if ($list !== false && $list !== '') {
            $on = $list === 'none' ? [] : explode(',', $list);
            $unknown = array_diff($on, self::FEATURES);
            if ($unknown !== []) {
                throw new \RuntimeException('config: features — нет таких флагов в IQ_FEATURES: ' . implode(', ', $unknown));
            }
            return array_map(static fn (string $f): bool => in_array($f, $on, true), array_combine(self::FEATURES, self::FEATURES));
        }
        if (!is_array($fromFile)) {
            throw new \RuntimeException("config: features — вида ['club' => true, …]");
        }
        foreach ($fromFile as $flag => $on) {
            if (!is_string($flag) || !is_bool($on)) {
                throw new \RuntimeException("config: features — вида ['club' => true, …] (true или false, без кавычек)");
            }
        }
        /** @var array<string, bool> $fromFile */
        return $fromFile;
    }

    /**
     * @param array<string, bool> $named
     * @return array<string, bool>
     */
    private static function resolveFeatures(string $env, array $named): array
    {
        $unknown = array_diff(array_keys($named), self::FEATURES);
        if ($unknown !== []) {
            throw new \RuntimeException('config: features — нет таких флагов: ' . implode(', ', $unknown) . ' (есть: ' . implode(', ', self::FEATURES) . ')');
        }
        return array_merge(array_fill_keys(self::FEATURES, $env !== 'prod'), $named);
    }

    /**
     * Секция-массив config.php как есть; формат проверяет конструктор.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null
     */
    private static function section(array $raw, string $name): ?array
    {
        $value = $raw[$name] ?? null;
        if ($value !== null && !is_array($value)) {
            throw new \RuntimeException("config: $name — массив ключей, см. config.example.php");
        }
        /** @var array<string, mixed>|null $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $mail
     * @return Mail
     */
    private static function checkMail(array $mail): array
    {
        $ok = is_string($mail['host'] ?? null) && $mail['host'] !== ''
            && is_int($mail['port'] ?? null) && $mail['port'] >= 1 && $mail['port'] <= 65535
            && is_string($mail['user'] ?? null) && is_string($mail['pass'] ?? null)
            && is_string($mail['from'] ?? null) && preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]{2,}$/D', $mail['from']) === 1
            && is_string($mail['from_name'] ?? null);
        if (!$ok) {
            throw new \RuntimeException("config: mail — ['host' => '…', 'port' => 465, 'user' => '…', 'pass' => '…', 'from' => 'почта', 'from_name' => '…']");
        }
        return ['host' => $mail['host'], 'port' => $mail['port'], 'user' => $mail['user'], 'pass' => $mail['pass'], 'from' => $mail['from'], 'from_name' => $mail['from_name']];
    }

    /**
     * @param array<string, mixed> $telegram
     * @return Telegram
     */
    private static function checkTelegram(array $telegram): array
    {
        // Формат токена — «<id бота>:<секрет>»; секрет вебхука Telegram принимает только из A-Z a-z 0-9 _ -, до 256 символов.
        $ok = is_string($telegram['bot_token'] ?? null) && preg_match('/^\d{5,}:[A-Za-z0-9_-]{30,}$/D', $telegram['bot_token']) === 1
            && is_string($telegram['bot_username'] ?? null) && preg_match('/^[A-Za-z0-9_]{5,32}$/D', $telegram['bot_username']) === 1
            && is_string($telegram['webhook_secret'] ?? null) && preg_match('/^[A-Za-z0-9_-]{16,256}$/D', $telegram['webhook_secret']) === 1;
        if (!$ok) {
            throw new \RuntimeException("config: telegram — ['bot_token' => '<id>:<секрет>', 'bot_username' => 'имя_бота', 'webhook_secret' => '16+ символов A-Z a-z 0-9 _ -']");
        }
        return ['bot_token' => $telegram['bot_token'], 'bot_username' => $telegram['bot_username'], 'webhook_secret' => $telegram['webhook_secret']];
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
