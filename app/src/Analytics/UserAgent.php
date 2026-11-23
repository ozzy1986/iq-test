<?php

declare(strict_types=1);

namespace Iq\Analytics;

/**
 * Разбор User-Agent на три грубых признака и флаг бота. Полную строку UA не храним: она почти уникальна
 * и вместе с остальным превращается в отпечаток браузера. Таблица маленькая и намеренно грубая —
 * для отчётов хватает «мобильный Safari на iOS».
 */
final readonly class UserAgent
{
    /** Краулеры, превью ссылок, мониторинг и HTTP-библиотеки. Пустой UA — тоже не человек. */
    private const string BOT = '~bot\b|bot/|crawl|spider|slurp|scrape|preview|headless|lighthouse|pagespeed|pingdom|uptime|'
        . 'monitor|facebookexternalhit|vkshare|whatsapp|telegrambot|yandex(?!browser|searchbrowser)|mediapartners|'
        . 'curl/|wget/|python|java/|go-http|okhttp|axios|node-fetch|httpclient|libwww|phantomjs|selenium|puppeteer|playwright~i';

    /** Первое совпадение выигрывает: порядок важен (Edge и Opera притворяются Chrome, Chrome — Safari). */
    private const array BROWSERS = [
        '~YaBrowser|YaSearchBrowser~' => 'yandex',
        '~Edg(e|A|iOS)?/~' => 'edge',
        '~OPR/|Opera~' => 'opera',
        '~SamsungBrowser~' => 'samsung',
        '~Firefox/|FxiOS~' => 'firefox',
        '~Chrome/|CriOS|Chromium~' => 'chrome',
        '~Safari/~' => 'safari',
    ];

    private const array OSES = [
        '~iPhone|iPad|iPod~' => 'ios',
        '~Android~' => 'android',
        '~CrOS~' => 'chromeos',
        '~Windows~' => 'windows',
        '~Mac OS X|Macintosh~' => 'macos',
        '~Linux~' => 'linux',
    ];

    /**
     * @param 'mobile'|'tablet'|'desktop' $device
     */
    public function __construct(
        public string $device,
        public string $os,
        public string $browser,
        public bool $bot,
    ) {
    }

    public static function parse(?string $ua): self
    {
        $ua = $ua ?? '';
        return new self(self::device($ua), self::first(self::OSES, $ua), self::first(self::BROWSERS, $ua), self::isBot($ua));
    }

    public static function isBot(?string $ua): bool
    {
        return $ua === null || trim($ua) === '' || preg_match(self::BOT, $ua) === 1;
    }

    /** @return 'mobile'|'tablet'|'desktop' */
    private static function device(string $ua): string
    {
        return match (true) {
            preg_match('~iPad|Tablet|PlayBook|Silk|Android(?!.*Mobile)~i', $ua) === 1 => 'tablet',
            preg_match('~Mobi|iPhone|iPod|Android|Windows Phone~i', $ua) === 1 => 'mobile',
            default => 'desktop',
        };
    }

    /** @param array<string, string> $table */
    private static function first(array $table, string $ua): string
    {
        foreach ($table as $regex => $name) {
            if (preg_match($regex, $ua) === 1) {
                return $name;
            }
        }
        return 'other';
    }
}
