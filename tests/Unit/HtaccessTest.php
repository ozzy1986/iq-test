<?php

declare(strict_types=1);

namespace Iq\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Защищает от случайных правок public_html/.htaccess: на хостинге его нельзя проверить локально
 * (Apache нет), поэтому фиксируем ключевые правила и их порядок.
 */
final class HtaccessTest extends TestCase
{
    /** @var list<string> */
    private array $rules;

    protected function setUp(): void
    {
        $path = dirname(__DIR__, 2) . '/public_html/.htaccess';
        $raw = file_get_contents($path);
        self::assertIsString($raw, 'public_html/.htaccess должен существовать');

        // Берём только директивы: пустые строки и комментарии отбрасываем.
        $this->rules = [];
        foreach (explode("\n", $raw) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $this->rules[] = $line;
        }
    }

    public function testDisablesIndexesAndMultiViewsAndSetsIndexFile(): void
    {
        self::assertContains('Options -Indexes -MultiViews', $this->rules);
        self::assertContains('DirectoryIndex index.php', $this->rules);
    }

    public function testRedirectsToHttpsWhenNeitherHttpsNorForwardedProtoIsSet(): void
    {
        self::assertContains('RewriteCond %{HTTPS} off', $this->rules);
        self::assertContains('RewriteCond %{HTTP:X-Forwarded-Proto} !https [NC]', $this->rules);
        self::assertContains('RewriteRule ^ https://iq.ozzy1986.com%{REQUEST_URI} [R=301,L]', $this->rules);
    }

    public function testRedirectsWwwToMainDomain(): void
    {
        self::assertContains('RewriteCond %{HTTP_HOST} ^www\.iq\.ozzy1986\.com$ [NC]', $this->rules);
    }

    public function testRoutesApiToApiPhp(): void
    {
        self::assertContains('RewriteRule ^api(/.*)?$ api.php [L,QSA]', $this->rules);
    }

    public function testFallsBackToIndexPhpOnlyForMissingFilesAndDirectories(): void
    {
        self::assertContains('RewriteCond %{REQUEST_FILENAME} !-f', $this->rules);
        self::assertContains('RewriteCond %{REQUEST_FILENAME} !-d', $this->rules);
        self::assertContains('RewriteRule ^ index.php [L,QSA]', $this->rules);
    }

    public function testMissingBuildAssetIs404BeforeAppFallback(): void
    {
        $assets = array_search('RewriteRule ^assets/ - [R=404,L]', $this->rules, true);
        $fallback = array_search('RewriteRule ^ index.php [L,QSA]', $this->rules, true);
        self::assertIsInt($assets);
        self::assertIsInt($fallback);
        self::assertSame('RewriteCond %{REQUEST_FILENAME} !-f', $this->rules[$assets - 1]);
        self::assertLessThan($fallback, $assets);
    }

    public function testDeniesDotfilesAndOtherPhpFiles(): void
    {
        self::assertContains('RewriteRule ^(.*/)?\.(?!well-known/) - [F,L]', $this->rules);
        self::assertContains('RewriteRule ^(?!(api|index)\.php$).*\.(?i:php)$ - [F,L]', $this->rules);
    }

    public function testDenyRulesComeBeforeRewrites(): void
    {
        // Порядок важен: запрещённый *.php не должен успеть уйти в index.php.
        $denyPhp = $this->indexOf('RewriteRule ^(?!(api|index)\.php$).*\.(?i:php)$ - [F,L]');
        $denyDot = $this->indexOf('RewriteRule ^(.*/)?\.(?!well-known/) - [F,L]');
        $api = $this->indexOf('RewriteRule ^api(/.*)?$ api.php [L,QSA]');
        $fallback = $this->indexOf('RewriteRule ^ index.php [L,QSA]');

        self::assertLessThan($api, $denyPhp);
        self::assertLessThan($api, $denyDot);
        self::assertLessThan($fallback, $api);
    }

    public function testDoesNotSetHeadersOrCachingHere(): void
    {
        // Заголовки и кэш задаёт PHP и nginx, а не .htaccess.
        foreach ($this->rules as $rule) {
            self::assertDoesNotMatchRegularExpression('/^(Header|ExpiresActive|ExpiresDefault|SetOutputFilter|AddOutputFilterByType)\b/i', $rule);
        }
    }

    private function indexOf(string $rule): int
    {
        $index = array_search($rule, $this->rules, true);
        self::assertIsInt($index, "Правило не найдено: {$rule}");
        return $index;
    }
}
