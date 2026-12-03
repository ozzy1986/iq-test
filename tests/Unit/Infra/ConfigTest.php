<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Infra;

use Iq\Infra\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private const array DB = ['host' => '', 'port' => 0, 'name' => '', 'user' => '', 'pass' => ''];
    private const string SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const array MAIL = ['host' => 'smtp.example', 'port' => 465, 'user' => 'bot@iq.example', 'pass' => 'p', 'from' => 'bot@iq.example', 'from_name' => 'IQ-тест'];
    private const array TELEGRAM = ['bot_token' => '123456:ABCdefGHIjklMNOpqrSTUvwxYZ0123456789', 'bot_username' => 'iq_test_bot', 'webhook_secret' => 'abcdefABCDEF0123456789_-'];

    private static function make(string $env = 'prod', string $origin = 'https://iq.example', string $secret = self::SECRET): Config
    {
        return new Config($env, $origin, $secret, self::DB, '/');
    }

    public function testValidProdConfigIsAccepted(): void
    {
        self::assertTrue(self::make()->isProd());
    }

    /**
     * Заглушка из config.example.php — 43 байта UTF-8, проверку «не короче 32» она проходила.
     * Забыли заменить — секрет подписи cookie и солей лимитов лежит в открытом репозитории.
     */
    public function testPlaceholderSecretFromTheExampleIsRejected(): void
    {
        $example = require dirname(__DIR__, 3) . '/app/config.example.php';
        self::assertIsArray($example);
        self::assertIsString($example['secret']);
        $this->expectException(\RuntimeException::class);
        self::make(secret: $example['secret']);
    }

    public function testNonAsciiOrShortSecretIsRejected(): void
    {
        foreach (['короткий', str_repeat('ж', 40), str_repeat('a', 31), str_repeat(' ', 40)] as $secret) {
            self::assertSame('secret', self::rejection(static fn () => self::make(secret: $secret)), "секрет «{$secret}»");
        }
    }

    /** Какое поле назвала ошибка конфигурации; 'accepted' — конфигурация принята. */
    private static function rejection(\Closure $build): string
    {
        try {
            $build();
        } catch (\RuntimeException $e) {
            return preg_match('/^config: (\w+)/', $e->getMessage(), $m) === 1 ? $m[1] : $e->getMessage();
        }
        return 'accepted';
    }

    /** Опечатка в env («production») делала сайт «не prod» — и включала display_errors. */
    public function testUnknownEnvIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        self::make(env: 'production');
    }

    /** Боевой сайт без https: cookie без Secure и без HSTS. Origin — ровно схема и хост, без пути. */
    public function testProdNeedsAnHttpsOrigin(): void
    {
        foreach (['', 'http://iq.example', 'https://iq.example/', 'https://iq.example/path', 'iq.example'] as $origin) {
            self::assertSame('origin', self::rejection(static fn () => self::make(origin: $origin)), "origin «{$origin}»");
        }
        self::assertFalse(self::make(env: 'dev', origin: 'http://localhost:5173')->isProd());
    }

    /** Хэш, который выдаёт password_hash(…, PASSWORD_ARGON2ID) — в config.php его кладут как есть. */
    private const string ARGON = '$argon2id$v=19$m=65536,t=4,p=1$UU4zTFp2eDhLNC9veVBudg$WMh0zb4pImNZkhlfbX/ZNv/WqwpkwhQAFyNN/tA0hjE';

    public function testAdminPasswordHashIsOptional(): void
    {
        self::assertNull(self::make()->adminPasswordHash, 'без хэша вход в админку закрыт, пароля по умолчанию нет');
        $config = new Config('prod', 'https://iq.example', self::SECRET, self::DB, '/', self::ARGON);
        self::assertSame(self::ARGON, $config->adminPasswordHash);
    }

    /**
     * Не argon2id — ошибка конфигурации, а не «вход никогда не удаётся»: bcrypt, открытый пароль,
     * хэш, испорченный подстановкой «$v» в двойных кавычках PHP, пустая строка.
     */
    public function testAdminPasswordHashMustBeArgon2id(): void
    {
        $bad = [
            '',
            'hunter2',
            password_hash('x', PASSWORD_BCRYPT),
            '$argon2i$v=19$m=65536,t=4,p=1$UU4zTFp2eDhLNC9veVBudg$WMh0zb4pImNZkhlfbX/ZNv/WqwpkwhQAFyNN/tA0hjE',
            '$argon2id=19,t=4,p=1$UU4zTFp2eDhLNC9veVBudg$WMh0zb4pImNZkhlfbX/ZNv/WqwpkwhQAFyNN/tA0hjE',
            self::ARGON . "\n",
            ' ' . self::ARGON,
        ];
        foreach ($bad as $hash) {
            $build = static fn () => new Config('prod', 'https://iq.example', self::SECRET, self::DB, '/', $hash);
            self::assertSame('admin', self::rejection($build), "хэш «{$hash}»");
        }
    }

    /** config.php: 'admin' => ['password_hash' => …]; нет секции или пустая строка — хэша нет. */
    public function testAdminPasswordHashIsReadFromConfigFile(): void
    {
        $cases = [
            "['admin' => ['password_hash' => '" . self::ARGON . "']]" => self::ARGON,
            "['admin' => ['password_hash' => '']]" => null,
            "['admin' => []]" => null,
            '[]' => null,
        ];
        foreach ($cases as $php => $expected) {
            self::assertSame($expected, self::loadWith($php)->adminPasswordHash, $php);
        }
    }

    /** Окружение перекрывает config.php (e2e-тесты админки подают свой хэш, не трогая файл). */
    public function testAdminPasswordHashCanComeFromTheEnvironment(): void
    {
        putenv('IQ_ADMIN_PASSWORD_HASH=' . self::ARGON);
        try {
            self::assertSame(self::ARGON, self::loadWith('[]')->adminPasswordHash);
            self::assertSame(self::ARGON, self::loadWith("['admin' => ['password_hash' => '']]")->adminPasswordHash);
        } finally {
            putenv('IQ_ADMIN_PASSWORD_HASH');
        }
        self::assertNull(self::loadWith('[]')->adminPasswordHash);
    }

    public function testNonStringAdminPasswordHashInConfigFileIsRejected(): void
    {
        foreach (["['admin' => ['password_hash' => 123]]", "['admin' => 'x']"] as $php) {
            self::assertSame('admin', self::rejection(static fn () => self::loadWith($php)), $php);
        }
    }

    public function testFeaturesAreOnInDevAndTestAndOffInProd(): void
    {
        foreach (['dev' => true, 'test' => true, 'prod' => false] as $env => $on) {
            $config = self::make(env: $env, origin: 'https://iq.example');
            self::assertSame(array_fill_keys(Config::FEATURES, $on), $config->features, $env);
        }
    }

    public function testUnknownFeatureNameIsRejected(): void
    {
        self::assertSame('features', self::rejection(static fn () => new Config('test', 'https://iq.example', self::SECRET, self::DB, '/', features: ['clb' => true])));
        $this->expectException(\LogicException::class);
        self::make(env: 'test')->enabled('clb');
    }

    /** config.php перекрывает только названные флаги; окружение IQ_FEATURES — весь список (остальные выключены). */
    public function testFeaturesComeFromConfigFileAndEnvironment(): void
    {
        $config = self::loadWith("['features' => ['club' => true, 'email' => false]]");
        self::assertTrue($config->enabled('club'));
        self::assertFalse($config->enabled('email'));
        self::assertTrue($config->enabled('duels'), 'в тестах (env=test) остальные флаги включены по умолчанию');

        putenv('IQ_FEATURES=club,telegram');
        try {
            $config = self::loadWith("['features' => ['email' => true]]");
            self::assertSame(['club', 'telegram'], array_keys(array_filter($config->features)));
            putenv('IQ_FEATURES=none');
            self::assertSame([], array_filter(self::loadWith('[]')->features));
        } finally {
            putenv('IQ_FEATURES');
        }
    }

    public function testBadFeaturesValueInConfigFileIsRejected(): void
    {
        foreach (["['features' => ['club' => 1]]", "['features' => 'club']", "['features' => ['nope' => true]]"] as $php) {
            self::assertSame('features', self::rejection(static fn () => self::loadWith($php)), $php);
        }
        putenv('IQ_FEATURES=club,nope');
        try {
            self::assertSame('features', self::rejection(static fn () => self::loadWith('[]')));
        } finally {
            putenv('IQ_FEATURES');
        }
    }

    /** Боевой сайт с включённым флагом и без ключей упал бы на первом письме или вебхуке — лучше сразу при загрузке. */
    public function testProdFeatureNeedsItsKeys(): void
    {
        self::assertSame('mail', self::rejection(static fn () => self::prod(['email' => true])));
        self::assertSame('telegram', self::rejection(static fn () => self::prod(['telegram' => true])));
        self::assertSame('accepted', self::rejection(static fn () => self::prod(['email' => true, 'telegram' => true], self::MAIL, self::TELEGRAM)));
        // В разработке и тестах письма и Telegram подменяются — ключи не нужны.
        self::assertSame('accepted', self::rejection(static fn () => new Config('dev', 'http://localhost:5173', self::SECRET, self::DB, '/')));
    }

    public function testMailAndTelegramKeysAreValidated(): void
    {
        $bad = [
            'mail' => [['host' => ''] + self::MAIL, ['port' => 0] + self::MAIL, ['port' => '587'] + self::MAIL, ['from' => 'не почта'] + self::MAIL],
            'telegram' => [
                ['bot_token' => 'abc'] + self::TELEGRAM,
                ['bot_username' => 'a b'] + self::TELEGRAM,
                ['webhook_secret' => 'short'] + self::TELEGRAM,
                ['webhook_secret' => str_repeat('я', 20)] + self::TELEGRAM,
            ],
        ];
        foreach ($bad['mail'] as $mail) {
            self::assertSame('mail', self::rejection(static fn () => new Config('test', 'https://iq.example', self::SECRET, self::DB, '/', mail: $mail)), json_encode($mail, JSON_UNESCAPED_UNICODE) ?: '');
        }
        foreach ($bad['telegram'] as $telegram) {
            self::assertSame('telegram', self::rejection(static fn () => new Config('test', 'https://iq.example', self::SECRET, self::DB, '/', telegram: $telegram)), json_encode($telegram) ?: '');
        }
        $config = self::loadWith("['mail' => " . var_export(self::MAIL, true) . ", 'telegram' => " . var_export(self::TELEGRAM, true) . ']');
        self::assertSame(self::MAIL, $config->mail);
        self::assertSame(self::TELEGRAM, $config->telegram);
        self::assertSame('mail', self::rejection(static fn () => self::loadWith("['mail' => 'smtp']")));
    }

    /**
     * @param array<string, bool> $features
     * @param array<string, mixed>|null $mail
     * @param array<string, mixed>|null $telegram
     */
    private static function prod(array $features, ?array $mail = null, ?array $telegram = null): Config
    {
        return new Config('prod', 'https://iq.example', self::SECRET, self::DB, '/', features: $features, mail: $mail, telegram: $telegram);
    }

    /** Config::load из временного корня с app/config.php; env/origin/secret/db перекрывает окружение тестов. */
    private static function loadWith(string $phpArray): Config
    {
        $root = sys_get_temp_dir() . '/iq-config-' . bin2hex(random_bytes(6));
        mkdir($root . '/app', 0700, true);
        file_put_contents($root . '/app/config.php', "<?php\nreturn $phpArray;\n");
        try {
            return Config::load($root);
        } finally {
            unlink($root . '/app/config.php');
            rmdir($root . '/app');
            rmdir($root);
        }
    }
}
