<?php

declare(strict_types=1);

namespace Iq\Share;

/**
 * Минимальный PDF из одной страницы с одной картинкой JPEG на всю страницу (DCTDecode). Без библиотек:
 * каталог, дерево страниц, страница, поток картинки, поток содержимого, таблица xref с точными смещениями.
 */
final class PdfWriter
{
    /** A4 в пунктах (1/72 дюйма). */
    public const float A4_LONG = 841.89;
    public const float A4_SHORT = 595.28;

    /** $pxWidth и $pxHeight — размеры JPEG в пикселях: они записываются в словарь картинки. */
    public static function jpegPage(string $jpeg, int $pxWidth, int $pxHeight, float $pageWidth = self::A4_LONG, float $pageHeight = self::A4_SHORT): string
    {
        $content = sprintf('q %.2F 0 0 %.2F 0 0 cm /Im0 Do Q', $pageWidth, $pageHeight);
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /XObject << /Im0 4 0 R >> >> /Contents 5 0 R >>', $pageWidth, $pageHeight),
            4 => sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n%s\nendstream",
                $pxWidth,
                $pxHeight,
                strlen($jpeg),
                $jpeg,
            ),
            5 => sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($content), $content),
        ];

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $number => $body) {
            $offsets[$number] = strlen($pdf);
            $pdf .= "$number 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 $count\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
