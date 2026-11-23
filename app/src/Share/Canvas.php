<?php

declare(strict_types=1);

namespace Iq\Share;

use GdImage;

/**
 * Тонкая обёртка над GD для карточки «поделиться» и сертификата: один шрифт (Onest, есть кириллица), цвета в
 * #rrggbb, текст по базовой линии. Нужна, чтобы обе картинки рисовались одним и тем же кодом и выглядели как сайт.
 * Imagick на хостинге нет, поэтому только GD + FreeType.
 *
 * Шрифт в файле один — вариативный, и GD берёт его основное начертание (Regular). Полужирный получается
 * «двойным ударом» со сдвигом на долю кегля: на крупных надписях это неотличимо от настоящего SemiBold.
 */
final class Canvas
{
    private GdImage $image;

    /** @var array<string, int> */
    private array $colors = [];

    public function __construct(public readonly int $width, public readonly int $height, private readonly string $fontPath, string $background)
    {
        if (!function_exists('imagettftext')) {
            throw new \RuntimeException('GD собран без FreeType: рисовать текст нечем');
        }
        if ($width < 1 || $height < 1) {
            throw new \InvalidArgumentException('Размер изображения должен быть положительным');
        }
        if (!is_file($this->fontPath)) {
            throw new \RuntimeException("Нет файла шрифта {$this->fontPath}");
        }
        $image = imagecreatetruecolor($width, $height);
        if ($image === false) {
            throw new \RuntimeException('Не удалось создать изображение');
        }
        $this->image = $image;
        imagealphablending($this->image, true);
        imagefilledrectangle($this->image, 0, 0, $width - 1, $height - 1, $this->color($background));
    }

    public function rect(int $x, int $y, int $w, int $h, string $fill): void
    {
        imagefilledrectangle($this->image, $x, $y, $x + $w - 1, $y + $h - 1, $this->color($fill));
    }

    /** Скруглённый прямоугольник; $border — необязательная рамка толщиной $borderWidth внутрь. */
    public function roundRect(int $x, int $y, int $w, int $h, int $radius, string $fill, ?string $border = null, int $borderWidth = 2): void
    {
        if ($border !== null) {
            $this->roundRect($x, $y, $w, $h, $radius, $border);
            $x += $borderWidth;
            $y += $borderWidth;
            $w -= 2 * $borderWidth;
            $h -= 2 * $borderWidth;
            $radius = max(0, $radius - $borderWidth);
        }
        $radius = min($radius, intdiv(min($w, $h), 2));
        $c = $this->color($fill);
        $d = $radius * 2;
        imagefilledrectangle($this->image, $x + $radius, $y, $x + $w - $radius - 1, $y + $h - 1, $c);
        imagefilledrectangle($this->image, $x, $y + $radius, $x + $w - 1, $y + $h - $radius - 1, $c);
        foreach ([[$x + $radius, $y + $radius], [$x + $w - $radius - 1, $y + $radius], [$x + $radius, $y + $h - $radius - 1], [$x + $w - $radius - 1, $y + $h - $radius - 1]] as [$cx, $cy]) {
            imagefilledellipse($this->image, $cx, $cy, $d, $d, $c);
        }
    }

    /** Ширина строки в пикселях при кегле $size (в px). */
    public function textWidth(string $text, int $size): int
    {
        $box = imagettfbbox($this->points($size), 0, $this->fontPath, $text);
        if ($box === false || !is_int($box[0]) || !is_int($box[2])) {
            return 0;
        }
        return $box[2] - $box[0];
    }

    /** Текст с левым краем $x и базовой линией $baseline. */
    public function text(int $x, int $baseline, string $text, int $size, string $color, bool $bold = false): void
    {
        $c = $this->color($color);
        $pt = $this->points($size);
        imagettftext($this->image, $pt, 0, $x, $baseline, $c, $this->fontPath, $text);
        if ($bold) {
            $shift = max(1, (int) round($size / 38));
            imagettftext($this->image, $pt, 0, $x + $shift, $baseline, $c, $this->fontPath, $text);
        }
    }

    /** Текст по центру относительно вертикали $centerX. */
    public function textCentered(int $centerX, int $baseline, string $text, int $size, string $color, bool $bold = false): void
    {
        $this->text($centerX - intdiv($this->textWidth($text, $size), 2), $baseline, $text, $size, $color, $bold);
    }

    /** Наибольший кегль не больше $size, при котором строка влезает в $maxWidth (но не меньше $min). */
    public function fitSize(string $text, int $size, int $maxWidth, int $min = 12): int
    {
        while ($size > $min && $this->textWidth($text, $size) > $maxWidth) {
            $size--;
        }
        return $size;
    }

    public function png(): string
    {
        return $this->capture(fn (): bool => imagepng($this->image, null, 9));
    }

    public function jpeg(int $quality): string
    {
        return $this->capture(fn (): bool => imagejpeg($this->image, null, $quality));
    }

    /** @param \Closure(): bool $encode */
    private function capture(\Closure $encode): string
    {
        ob_start();
        $ok = $encode();
        $bytes = ob_get_clean();
        if (!$ok || !is_string($bytes) || $bytes === '') {
            throw new \RuntimeException('Не удалось закодировать изображение');
        }
        return $bytes;
    }

    /** GD принимает кегль в пунктах (при 96 dpi: pt = px · 0,75) — в коде размеры в пикселях. */
    private function points(int $px): float
    {
        return $px * 0.75;
    }

    private function color(string $hex): int
    {
        if (isset($this->colors[$hex])) {
            return $this->colors[$hex];
        }
        $bytes = preg_match('/^#[0-9a-f]{6}$/Di', $hex) === 1 ? hex2bin(substr($hex, 1)) : false;
        if ($bytes === false) {
            throw new \InvalidArgumentException("Цвет вида #rrggbb, а не «{$hex}»");
        }
        $index = imagecolorallocate($this->image, ord($bytes[0]), ord($bytes[1]), ord($bytes[2]));
        if ($index === false) {
            throw new \RuntimeException('Не удалось выделить цвет');
        }
        return $this->colors[$hex] = $index;
    }
}
