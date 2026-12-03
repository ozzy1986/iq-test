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
    /** Кривая звезды знака: четыре кубические кривые Безье в квадрате 24×24 (web/src/brand.tsx, STAR). */
    private const array STAR = [
        [[12, 0], [12.9, 7.3], [16.7, 11.1], [24, 12]],
        [[24, 12], [16.7, 12.9], [12.9, 16.7], [12, 24]],
        [[12, 24], [11.1, 16.7], [7.3, 12.9], [0, 12]],
        [[0, 12], [7.3, 11.1], [11.1, 7.3], [12, 0]],
    ];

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

    /**
     * Мягкое свечение (туманность, ореол за числом): яркость плавно спадает от центра к краю (smoothstep).
     * $strength — непрозрачность в центре, 0..1. Пятно считается по точкам в 8 раз мельче и растягивается:
     * так оно и гладкое, и в десятки раз быстрее, чем заливать большие круги один в другом.
     */
    public function glow(int $cx, int $cy, int $radius, string $color, float $strength): void
    {
        $k = 8;
        $n = max(2, (int) ceil(2 * $radius / $k));
        $tmp = imagecreatetruecolor($n, $n);
        if ($tmp === false) {
            throw new \RuntimeException('Не удалось создать изображение');
        }
        [$r, $g, $b] = self::rgb($color);
        imagealphablending($tmp, false);
        $half = ($n - 1) / 2;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $t = min(1.0, hypot($x - $half, $y - $half) / $half);
                $opacity = $strength * (1 - $t * $t * (3 - 2 * $t));
                imagesetpixel($tmp, $x, $y, (int) imagecolorallocatealpha($tmp, $r, $g, $b, self::transparency($opacity)));
            }
        }
        imagecopyresampled($this->image, $tmp, $cx - $radius, $cy - $radius, 0, 0, 2 * $radius, 2 * $radius, $n, $n);
    }

    /** Звёздное небо: $count точек; положение, размер и яркость — от $seed, картинка каждый раз одна и та же. */
    public function sky(int $count, int $seed): void
    {
        $next = static function () use (&$seed): float {
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
            return $seed / 0x7fffffff;
        };
        for ($i = 0; $i < $count; $i++) {
            $x = (int) ($next() * $this->width);
            $y = (int) ($next() * $this->height);
            $size = $next();
            $c = $this->alpha('#ffffff', 0.25 + 0.6 * $next());
            if ($size < 0.72) {
                imagesetpixel($this->image, $x, $y, $c);
            } else {
                $this->dot($x, $y, $size < 0.94 ? 3 : 5, '#ffffff', 0.35 + 0.5 * $next());
            }
        }
    }

    /** Полоса с круглыми концами и переходом цвета слева направо (фирменный градиент кнопок). */
    public function gradientBar(int $x, int $y, int $w, int $h, string $from, string $to): void
    {
        $half = intdiv($h, 2);
        $w = max($w, $h);
        [$r1, $g1, $b1] = self::rgb($from);
        [$r2, $g2, $b2] = self::rgb($to);
        $this->dot($x + $half, $y + $half, $h, $from);
        $this->dot($x + $w - $half, $y + $half, $h, $to);
        for ($i = $half; $i <= $w - $half; $i++) {
            $t = $i / $w;
            $c = (int) imagecolorallocate($this->image, self::mix($r1, $r2, $t), self::mix($g1, $g2, $t), self::mix($b1, $b2, $t));
            imageline($this->image, $x + $i, $y, $x + $i, $y + $h - 1, $c);
        }
    }

    /** Гладкий круг диаметром $d. */
    public function dot(int $cx, int $cy, int $d, string $color, float $opacity = 1.0): void
    {
        $this->stamp($cx - intdiv($d, 2), $cy - intdiv($d, 2), $d, $d, $color, $opacity,
            static function (GdImage $tmp, int $k, int $c) use ($d): void {
                imagefilledellipse($tmp, intdiv($d * $k, 2), intdiv($d * $k, 2), $d * $k - 1, $d * $k - 1, $c);
            });
    }

    /** Четырёхлучевая звезда знака (та же кривая, что в web/src/brand.tsx) с центром в точке и «радиусом» $r. */
    public function star(int $cx, int $cy, int $r, string $color): void
    {
        $this->stamp($cx - $r, $cy - $r, 2 * $r, 2 * $r, $color, 1.0, static function (GdImage $tmp, int $k, int $c) use ($r): void {
            $scale = 2 * $r * $k / 24;
            $points = [];
            foreach (self::STAR as [$a, $b, $cc, $d]) {
                for ($i = 0; $i < 10; $i++) {
                    $t = $i / 10;
                    $u = 1 - $t;
                    foreach ([0, 1] as $axis) {
                        $points[] = (int) round($scale * ($u ** 3 * $a[$axis] + 3 * $u * $u * $t * $b[$axis] + 3 * $u * $t * $t * $cc[$axis] + $t ** 3 * $d[$axis]));
                    }
                }
            }
            imagefilledpolygon($tmp, $points, $c);
        });
    }

    /** Знак бренда: сетка 3×3 из точек, на месте девятой — звезда. $size — сторона знака, $x, $y — левый верхний угол. */
    public function mark(int $x, int $y, int $size, string $dots, string $star): void
    {
        $unit = $size / 32;
        foreach ([6, 16, 26] as $row => $gy) {
            foreach ([6, 16, 26] as $col => $gx) {
                $cx = $x + (int) round($gx * $unit);
                $cy = $y + (int) round($gy * $unit);
                if ($row === 2 && $col === 2) {
                    $this->star($cx, $cy, (int) round(7.4 * $unit), $star);
                } else {
                    // Точки бледнеют к правому нижнему углу — взгляд идёт к звезде.
                    $this->dot($cx, $cy, max(3, (int) round(5.4 * $unit)), $dots, 1 - 0.14 * ($row + $col));
                }
            }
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

    /**
     * Гладкая фигура: у GD нет сглаживания заливок, поэтому она рисуется в 4 раза крупнее на прозрачной подложке и
     * уменьшается. Подложка того же цвета, что фигура (только прозрачная) — иначе края при уменьшении темнеют.
     *
     * @param \Closure(GdImage, int, int): void $draw холст, масштаб, цвет заливки
     */
    private function stamp(int $x, int $y, int $w, int $h, string $color, float $opacity, \Closure $draw): void
    {
        $k = 4;
        $tmp = imagecreatetruecolor(max(1, $w * $k), max(1, $h * $k));
        if ($tmp === false) {
            throw new \RuntimeException('Не удалось создать изображение');
        }
        [$r, $g, $b] = self::rgb($color);
        imagealphablending($tmp, false);
        imagefilledrectangle($tmp, 0, 0, $w * $k - 1, $h * $k - 1, (int) imagecolorallocatealpha($tmp, $r, $g, $b, 127));
        $draw($tmp, $k, (int) imagecolorallocatealpha($tmp, $r, $g, $b, self::transparency($opacity)));
        imagecopyresampled($this->image, $tmp, $x, $y, 0, 0, $w, $h, $w * $k, $h * $k);
    }

    /** Цвет с прозрачностью: $opacity 0..1. */
    private function alpha(string $hex, float $opacity): int
    {
        [$r, $g, $b] = self::rgb($hex);
        $index = imagecolorallocatealpha($this->image, $r, $g, $b, self::transparency($opacity));
        if ($index === false) {
            throw new \RuntimeException('Не удалось выделить цвет');
        }
        return $index;
    }

    /**
     * Прозрачность в шкале GD (она обратная: 0 — непрозрачный, 127 — невидимый) из непрозрачности 0..1.
     *
     * @return int<0, 127>
     */
    private static function transparency(float $opacity): int
    {
        return max(0, min(127, 127 - (int) round(127 * $opacity)));
    }

    /**
     * Канал цвета на доле $t пути от $from к $to.
     *
     * @return int<0, 255>
     */
    private static function mix(int $from, int $to, float $t): int
    {
        return max(0, min(255, (int) round($from + ($to - $from) * $t)));
    }

    /** @return array{int<0, 255>, int<0, 255>, int<0, 255>} */
    private static function rgb(string $hex): array
    {
        $bytes = preg_match('/^#[0-9a-f]{6}$/Di', $hex) === 1 ? hex2bin(substr($hex, 1)) : false;
        if ($bytes === false) {
            throw new \InvalidArgumentException("Цвет вида #rrggbb, а не «{$hex}»");
        }
        return [ord($bytes[0]), ord($bytes[1]), ord($bytes[2])];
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
        [$r, $g, $b] = self::rgb($hex);
        $index = imagecolorallocate($this->image, $r, $g, $b);
        if ($index === false) {
            throw new \RuntimeException('Не удалось выделить цвет');
        }
        return $this->colors[$hex] = $index;
    }
}
