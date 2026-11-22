<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Infra;

use Iq\Infra\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private const array DB = ['host' => '', 'port' => 0, 'name' => '', 'user' => '', 'pass' => ''];
    private const string SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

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
}
