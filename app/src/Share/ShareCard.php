<?php

declare(strict_types=1);

namespace Iq\Share;

/**
 * Карточка для превью ссылки (Open Graph), 1200×630 PNG: IQ, процентиль, уровень и адрес сайта.
 * Цвета — токены web/src/styles.css (--bg, --surface, --border, --text, --accent), чтобы картинка выглядела как сайт.
 */
final readonly class ShareCard
{
    public const int WIDTH = 1200;
    public const int HEIGHT = 630;

    public function __construct(private string $fontPath, private string $host)
    {
    }

    public function render(int $iq, int $percentile, string $level): string
    {
        $c = new Canvas(self::WIDTH, self::HEIGHT, $this->fontPath, Palette::BG);
        $c->roundRect(40, 40, self::WIDTH - 80, self::HEIGHT - 80, 36, Palette::SURFACE, Palette::BORDER, 2);

        // Слева — само число: оно же главное, что человек хочет показать.
        $c->text(100, 160, 'Мой результат IQ-теста', 34, Palette::MUTED);
        $c->text(92, 420, (string) $iq, 260, Palette::ACCENT, true);

        // Справа — что оно значит.
        $x = 660;
        $pill = 'Уровень: ' . $level;
        $size = 34;
        $pillWidth = $c->textWidth($pill, $size) + 56;
        $c->roundRect($x, 224, $pillWidth, 68, 34, Palette::ACCENT_SOFT);
        $c->text($x + 28, 270, $pill, $size, Palette::ACCENT);

        $c->text($x, 346, 'Выше, чем у', 38, Palette::MUTED);
        $c->text($x, 432, $percentile . '% людей', 80, Palette::INK, true);

        $bar = 400;
        $c->roundRect($x, 478, $bar, 16, 8, Palette::BG_SOFT);
        $c->roundRect($x, 478, max(16, intdiv($bar * $percentile, 100)), 16, 8, Palette::ACCENT);

        $c->text(100, 528, $this->host, 30, Palette::FAINT);
        return $c->png();
    }
}
