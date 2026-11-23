<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Share;

use Iq\Share\Certificate;
use Iq\Share\PdfWriter;
use PHPUnit\Framework\TestCase;

/** Минимальный PDF: заголовок, хвост, смещения xref, вложенный JPEG. */
final class PdfWriterTest extends TestCase
{
    private const string FONT = __DIR__ . '/../../../app/data/fonts/Onest-Variable.ttf';

    private static function jpeg(): string
    {
        $image = imagecreatetruecolor(40, 20);
        self::assertNotFalse($image);
        ob_start();
        imagejpeg($image, null, 80);
        return (string) ob_get_clean();
    }

    public function testHasHeaderAndTrailer(): void
    {
        $pdf = PdfWriter::jpegPage(self::jpeg(), 40, 20);
        self::assertStringStartsWith("%PDF-1.4\n", $pdf);
        self::assertStringEndsWith("%%EOF\n", $pdf);
        self::assertStringContainsString('/Root 1 0 R', $pdf);
        self::assertStringContainsString('/Size 6', $pdf);
        self::assertStringContainsString('/Filter /DCTDecode', $pdf);
        self::assertStringContainsString('/MediaBox [0 0 841.89 595.28]', $pdf);
    }

    public function testXrefOffsetsPointAtObjects(): void
    {
        $pdf = PdfWriter::jpegPage(self::jpeg(), 40, 20);

        self::assertSame(1, preg_match('/startxref\n(\d+)\n%%EOF\n$/D', $pdf, $m));
        $xref = (int) $m[1];
        self::assertSame('xref', substr($pdf, $xref, 4));

        self::assertSame(1, preg_match('/^xref\n0 (\d+)\n/', substr($pdf, $xref), $head));
        $count = (int) $head[1];
        self::assertSame(6, $count);

        $lines = explode("\n", substr($pdf, $xref + strlen($head[0]), $count * 20));
        self::assertSame('0000000000 65535 f ', $lines[0]);
        for ($n = 1; $n < $count; $n++) {
            self::assertMatchesRegularExpression('/^\d{10} 00000 n $/D', $lines[$n]);
            $offset = (int) substr($lines[$n], 0, 10);
            self::assertSame("$n 0 obj\n", substr($pdf, $offset, strlen("$n 0 obj\n")), "объект $n");
        }
    }

    public function testImageStreamLengthMatchesAndKeepsJpegBytes(): void
    {
        $jpeg = self::jpeg();
        $pdf = PdfWriter::jpegPage($jpeg, 40, 20);
        self::assertStringContainsString('/Length ' . strlen($jpeg) . " >>\nstream\n$jpeg\nendstream", $pdf);
        self::assertStringContainsString('/Width 40 /Height 20', $pdf);
    }

    public function testCertificateIsAValidPdfPageWithAReasonableSize(): void
    {
        $pdf = (new Certificate(self::FONT, 'iq.example'))->render(118, 87, 'Выше среднего', new \DateTimeImmutable('2026-11-22 12:00:00', new \DateTimeZone('UTC')), 'Иван');
        self::assertStringStartsWith('%PDF-1.4', $pdf);
        self::assertLessThan(400 * 1024, strlen($pdf));
        self::assertSame(1, substr_count($pdf, '/Type /Page '));
    }

    public function testNameIsTrimmedCleanedAndCut(): void
    {
        self::assertSame('Иван Петров', Certificate::cleanName("  Иван\x00 \x07Петров\n"));
        self::assertSame('', Certificate::cleanName(" \t\n "));
        self::assertSame(60, mb_strlen(Certificate::cleanName(str_repeat('Я', 100))));
        self::assertSame('', Certificate::cleanName("\xff\xfe"), 'не UTF-8 — не имя');
        self::assertSame('ab', Certificate::cleanName("a\u{202E}b"), 'невидимые символы форматирования убираются');
        self::assertSame('Анна Мария', Certificate::cleanName("Анна\tМария"));
    }
}
