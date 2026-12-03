<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Page;

use Iq\Page\PageMeta;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PageMetaTest extends TestCase
{
    private const string ORIGIN = 'https://iq.ozzy1986.com';

    public function testHomeIsIndexableWithCanonicalAndOpenGraph(): void
    {
        $head = (new PageMeta(self::ORIGIN))->head('/');

        self::assertStringContainsString('<title>IQ-тест онлайн — 30 заданий на логику и мышление</title>', $head);
        self::assertStringContainsString('<meta name="robots" content="index,follow">', $head);
        self::assertStringContainsString('<link rel="canonical" href="https://iq.ozzy1986.com/">', $head);
        self::assertStringContainsString('<meta property="og:type" content="website">', $head);
        self::assertStringContainsString('<meta property="og:site_name" content="IQ-тест онлайн">', $head);
        self::assertStringContainsString('<meta property="og:url" content="https://iq.ozzy1986.com/">', $head);
        self::assertStringContainsString('<meta property="og:image" content="https://iq.ozzy1986.com/og.png">', $head);
        self::assertStringContainsString('<meta property="og:image:width" content="1200">', $head);
        self::assertStringContainsString('<meta property="og:image:height" content="630">', $head);
        self::assertStringContainsString('<meta property="og:locale" content="ru_RU">', $head);
        self::assertStringContainsString('<meta name="twitter:card" content="summary_large_image">', $head);
        self::assertStringContainsString('<meta name="theme-color" content="#060a1c">', $head);
        self::assertStringContainsString('<meta name="description" content="Пройдите IQ-тест за 15 минут', $head);
    }

    #[DataProvider('hiddenPaths')]
    public function testPrivateAndUnknownPathsAreNoindexWithoutCanonical(string $path): void
    {
        $head = (new PageMeta(self::ORIGIN))->head($path);

        self::assertStringContainsString('<meta name="robots" content="noindex">', $head);
        self::assertStringNotContainsString('index,follow', $head);
        self::assertStringNotContainsString('rel="canonical"', $head);
        self::assertStringContainsString('<meta property="og:url" content="https://iq.ozzy1986.com/">', $head);
    }

    /** @return iterable<string, array{string}> */
    public static function hiddenPaths(): iterable
    {
        yield 'тест' => ['/t/0b9c6a52-1a3f-4c5e-9d2e-7f6a8b1c2d3e'];
        yield 'оплата' => ['/t/0b9c6a52-1a3f-4c5e-9d2e-7f6a8b1c2d3e/checkout'];
        yield 'админка' => ['/admin'];
        yield 'админка, вложенный путь' => ['/admin/funnel'];
        yield 'неизвестный путь' => ['/nope'];
        yield 'похожий на админку' => ['/administrator'];
        yield 'главная с лишним слэшем' => ['//'];
    }

    public function testAdminHasOwnTitleAndLightBrowserBar(): void
    {
        $head = (new PageMeta(self::ORIGIN))->head('/admin/x');
        self::assertStringContainsString('<title>Админка — IQ-тест</title>', $head);
        self::assertStringContainsString('<meta name="theme-color" content="#f3f5f2">', $head, 'админка светлая, сайт — тёмный');
    }

    public function testValuesAreEscaped(): void
    {
        $head = (new PageMeta('https://a.test/"><script>'))->head('/');

        self::assertStringNotContainsString('<script>', $head);
        self::assertStringContainsString('&quot;&gt;&lt;script&gt;', $head);
    }

    public function testInjectReplacesMarkerAndDropsStaticTitle(): void
    {
        $template = "<html><head>\n<meta charset=\"UTF-8\">\n" . PageMeta::MARKER . "\n<title>Dev</title>\n</head><body></body></html>";

        $html = (new PageMeta(self::ORIGIN))->inject($template, '/');

        self::assertStringNotContainsString(PageMeta::MARKER, $html);
        self::assertStringNotContainsString('<title>Dev</title>', $html);
        self::assertSame(1, substr_count($html, '<title>'));
        self::assertSame(1, substr_count($html, 'name="description"'));
        self::assertStringContainsString('og:image', $html);
    }

    public function testInjectWithoutMarkerGoesBeforeHeadEnd(): void
    {
        $html = (new PageMeta(self::ORIGIN))->inject('<html><head><title>Old</title></head><body>x</body></html>', '/');

        self::assertMatchesRegularExpression('#og:image.*</head><body>x</body>#s', $html);
        self::assertStringNotContainsString('Old', $html);
    }
}
