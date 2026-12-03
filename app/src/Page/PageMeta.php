<?php

declare(strict_types=1);

namespace Iq\Page;

use Iq\Scoring\Scorer;
use Iq\Share\SharedResult;

/**
 * Мета-теги страницы для поисковиков и превью ссылок (Telegram, соцсети): title, description, canonical,
 * Open Graph, Twitter Card, theme-color, robots. Чистая функция пути и origin сайта, без базы.
 *
 * Подстановка в шаблон app/views/app.html — {@see self::inject()}: комментарий-маркер <!--iq:meta--> заменяется
 * тегами, а статический <title> шаблона (он нужен только dev-серверу Vite) убирается, чтобы не было дубля.
 * Индексируется только главная; /t/*, /admin* и любые неизвестные пути получают noindex и без canonical.
 */
final readonly class PageMeta
{
    public const string MARKER = '<!--iq:meta-->';

    private const string SITE_NAME = 'IQ-тест онлайн';
    private const string TITLE = 'IQ-тест онлайн — 30 заданий на логику и мышление';
    private const string DESCRIPTION = 'Пройдите IQ-тест за 15 минут: 30 заданий — визуальные паттерны, числовые ряды, логика и слова. Результат сразу.';
    private const string ADMIN_TITLE = 'Админка — IQ-тест';
    private const string IMAGE_PATH = '/og.png';
    private const string IMAGE_ALT = 'IQ-тест: узнайте свой IQ за 15 минут — 30 заданий, результат сразу';
    private const int IMAGE_WIDTH = 1200;
    private const int IMAGE_HEIGHT = 630;
    /** Цвет панели браузера: --bg из web/src/styles.css — ночное небо сайта и светлая админка (html.adm). */
    private const string THEME_COLOR = '#060a1c';
    private const string ADMIN_THEME_COLOR = '#f3f5f2';

    /** @param string $origin https://iq.ozzy1986.com — без завершающего слэша и пути (Config::$origin) */
    public function __construct(private string $origin)
    {
    }

    /**
     * Теги для вставки в <head> (по одному на строку). $share — страница /s/{id}: заголовок, описание и картинка
     * превью берутся из результата, остальное (noindex, без canonical) — как у любой не главной страницы.
     */
    public function head(string $path, ?SharedResult $share = null): string
    {
        $indexable = $path === '/';
        $title = self::isAdmin($path) ? self::ADMIN_TITLE : self::TITLE;
        $description = self::DESCRIPTION;
        $url = $this->origin . $path;
        $image = $this->origin . self::IMAGE_PATH;
        $imageAlt = self::IMAGE_ALT;
        if ($share !== null) {
            $level = Scorer::levelFor($share->iq)['title'];
            $title = "IQ {$share->iq} — результат IQ-теста";
            $description = "Выше, чем у {$share->percentile}% людей. Уровень: $level. Пройдите тест и узнайте свой IQ за 15 минут.";
            $image = $this->origin . '/api/share/' . $share->shareId . '.png';
            $imageAlt = "IQ {$share->iq}: выше, чем у {$share->percentile}% людей";
        }

        $tags = [
            '<title>' . self::e($title) . '</title>',
            self::meta('name', 'description', $description),
            self::meta('name', 'robots', $indexable ? 'index,follow' : 'noindex'),
        ];
        if ($indexable) {
            $tags[] = '<link rel="canonical" href="' . self::e($url) . '">';
        }
        $tags = [
            ...$tags,
            self::meta('name', 'theme-color', self::isAdmin($path) ? self::ADMIN_THEME_COLOR : self::THEME_COLOR),
            self::meta('property', 'og:type', 'website'),
            self::meta('property', 'og:site_name', self::SITE_NAME),
            self::meta('property', 'og:title', $title),
            self::meta('property', 'og:description', $description),
            self::meta('property', 'og:url', $indexable || $share !== null ? $url : $this->origin . '/'),
            self::meta('property', 'og:locale', 'ru_RU'),
            self::meta('property', 'og:image', $image),
            self::meta('property', 'og:image:type', 'image/png'),
            self::meta('property', 'og:image:width', (string) self::IMAGE_WIDTH),
            self::meta('property', 'og:image:height', (string) self::IMAGE_HEIGHT),
            self::meta('property', 'og:image:alt', $imageAlt),
            self::meta('name', 'twitter:card', 'summary_large_image'),
            self::meta('name', 'twitter:title', $title),
            self::meta('name', 'twitter:description', $description),
            self::meta('name', 'twitter:image', $image),
        ];
        return implode("\n    ", $tags);
    }

    /** Подставляет теги в шаблон; без маркера (старый шаблон) — перед </head>. */
    public function inject(string $html, string $path, ?SharedResult $share = null): string
    {
        $head = $this->head($path, $share);
        $html = preg_replace('#<title>.*?</title>\s*#su', '', $html) ?? $html;
        if (str_contains($html, self::MARKER)) {
            return str_replace(self::MARKER, $head, $html);
        }
        $at = stripos($html, '</head>');
        return $at === false ? $html : substr($html, 0, $at) . '    ' . $head . "\n  " . substr($html, $at);
    }

    private static function isAdmin(string $path): bool
    {
        return $path === '/admin' || str_starts_with($path, '/admin/');
    }

    private static function meta(string $attr, string $name, string $content): string
    {
        return '<meta ' . $attr . '="' . self::e($name) . '" content="' . self::e($content) . '">';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
