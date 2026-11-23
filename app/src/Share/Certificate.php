<?php

declare(strict_types=1);

namespace Iq\Share;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Сертификат: страница A4 (альбомная) рисуется GD в JPEG 1754×1240 (150 dpi — читается при печати, файл около
 * 100 КБ) и вкладывается в PDF без внешних библиотек ({@see PdfWriter}).
 */
final readonly class Certificate
{
    public const int WIDTH = 1754;
    public const int HEIGHT = 1240;
    public const int NAME_MAX = 60;

    public function __construct(private string $fontPath, private string $host)
    {
    }

    /** Имя из запроса: управляющие символы убираются, края обрезаются, не длиннее 60 символов. Пусто — без имени. */
    public static function cleanName(string $raw): string
    {
        // Не UTF-8 — это не имя: preg с /u вернёт null. Табуляция и перевод строки — пробелы, прочие управляющие
        // и невидимые символы (в том числе переключатели направления текста) — убираются.
        $name = preg_replace(['/[\t\n\r\p{Zl}\p{Zp}]+/u', '/\p{C}+/u', '/ {2,}/'], [' ', '', ' '], $raw);
        if ($name === null) {
            return '';
        }
        $name = trim($name);
        return trim(mb_substr($name, 0, self::NAME_MAX));
    }

    /** Страница сертификата как JPEG (отдельно от PDF — чтобы её можно было посмотреть глазами). */
    public function renderJpeg(int $iq, int $percentile, string $level, DateTimeImmutable $finishedAt, string $name = ''): string
    {
        $c = new Canvas(self::WIDTH, self::HEIGHT, $this->fontPath, Palette::BG);
        $mid = intdiv(self::WIDTH, 2);
        $c->roundRect(50, 50, self::WIDTH - 100, self::HEIGHT - 100, 44, Palette::SURFACE, Palette::BORDER, 3);
        $c->roundRect(90, 90, self::WIDTH - 180, self::HEIGHT - 180, 28, Palette::SURFACE, Palette::ACCENT_SOFT, 4);

        $c->textCentered($mid, 240, 'Сертификат', 130, Palette::INK, true);
        $c->textCentered($mid, 310, 'о прохождении IQ-теста', 44, Palette::MUTED);

        if ($name !== '') {
            $c->textCentered($mid, 395, 'Выдан', 34, Palette::FAINT);
            $size = $c->fitSize($name, 78, self::WIDTH - 360, 28);
            $c->textCentered($mid, 395 + 20 + $size, $name, $size, Palette::INK, true);
        }

        $c->textCentered($mid, 585, 'IQ', 48, Palette::MUTED);
        $c->textCentered($mid, 840, (string) $iq, 270, Palette::ACCENT, true);

        $c->textCentered($mid, 925, 'Выше, чем у ' . $percentile . '% людей', 52, Palette::INK, true);
        $c->textCentered($mid, 990, 'Уровень: ' . $level, 44, Palette::MUTED);

        $date = $finishedAt->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y');
        $c->textCentered($mid, 1075, 'Дата прохождения: ' . $date, 36, Palette::MUTED);
        $c->textCentered($mid, 1125, $this->host, 30, Palette::FAINT);
        return $c->jpeg(84);
    }

    public function render(int $iq, int $percentile, string $level, DateTimeImmutable $finishedAt, string $name = ''): string
    {
        return PdfWriter::jpegPage($this->renderJpeg($iq, $percentile, $level, $finishedAt, $name), self::WIDTH, self::HEIGHT);
    }
}
