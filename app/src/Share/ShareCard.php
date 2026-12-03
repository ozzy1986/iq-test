<?php

declare(strict_types=1);

namespace Iq\Share;

/**
 * Карточка для превью ссылки (Open Graph), 1200×630 PNG: IQ, процентиль, уровень и адрес сайта.
 * Выглядит как сайт: ночное небо с туманностью, знак бренда, число светится. Цвета — {@see Palette}.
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
        // Небо: фиолетовая туманность за числом, синяя — в правом нижнему углу, поверх — звёзды.
        $c->glow(300, 300, 620, Palette::NEBULA, 0.5);
        $c->glow(1180, 700, 520, Palette::NEBULA_2, 0.3);
        $c->sky(150, 20261203);

        $c->mark(92, 62, 60, Palette::INK, Palette::ACCENT);
        $c->text(170, 106, 'IQ-тест', 36, Palette::INK, true);

        // Слева — само число: оно же главное, что человек хочет показать.
        $c->text(96, 228, 'Мой результат', 36, Palette::MUTED);
        $digits = (string) $iq;
        $c->glow(96 + intdiv($c->textWidth($digits, 270), 2), 370, 250, Palette::ACCENT, 0.42);
        $c->text(88, 478, $digits, 270, Palette::INK, true);

        // Справа — что оно значит.
        $x = 660;
        $pill = 'Уровень: ' . $level;
        $size = 34;
        $pillWidth = $c->textWidth($pill, $size) + 56;
        $c->roundRect($x, 232, $pillWidth, 68, 34, Palette::ACCENT_SOFT, Palette::ACCENT, 2);
        $c->text($x + 28, 278, $pill, $size, Palette::INK);

        $c->text($x, 362, 'Выше, чем у', 38, Palette::MUTED);
        $c->text($x, 448, $percentile . '% людей', 80, Palette::INK, true);

        // Шкала: градиент кнопок сайта, на конце — звезда «вы здесь».
        $bar = 420;
        $filled = max(24, intdiv($bar * $percentile, 100));
        $c->roundRect($x, 494, $bar, 16, 8, Palette::BG_SOFT);
        $c->gradientBar($x, 494, $filled, 16, Palette::ACCENT, Palette::ACCENT_2);
        $c->star($x + $filled, 502, 22, Palette::INK);

        $c->text(96, 566, $this->host, 30, Palette::FAINT);
        return $c->png();
    }
}
