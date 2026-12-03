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
        // Светлая «бумага» с двойной рамкой — тёмно-синей и золотой, в углах звёзды знака: сертификат печатают,
        // а на странице результата его превью выглядит так же.
        $c = new Canvas(self::WIDTH, self::HEIGHT, $this->fontPath, Palette::PAPER);
        $mid = intdiv(self::WIDTH, 2);
        $c->roundRect(44, 44, self::WIDTH - 88, self::HEIGHT - 88, 30, Palette::PAPER, Palette::PAPER_INK, 7);
        $c->roundRect(66, 66, self::WIDTH - 132, self::HEIGHT - 132, 18, Palette::PAPER, Palette::PAPER_GOLD, 3);
        $c->roundRect(84, 84, self::WIDTH - 168, self::HEIGHT - 168, 10, Palette::PAPER, Palette::PAPER_LINE, 2);
        foreach ([[124, 124], [self::WIDTH - 124, 124], [124, self::HEIGHT - 124], [self::WIDTH - 124, self::HEIGHT - 124]] as [$sx, $sy]) {
            $c->star($sx, $sy, 26, Palette::PAPER_GOLD);
        }

        $c->mark($mid - 32, 122, 64, Palette::PAPER_INK, Palette::PAPER_GOLD);
        $c->textCentered($mid, 318, 'Сертификат', 124, Palette::PAPER_INK, true);
        $c->textCentered($mid, 384, 'о прохождении IQ-теста', 44, Palette::PAPER_MUTED);

        if ($name !== '') {
            $c->textCentered($mid, 452, 'Выдан', 32, Palette::PAPER_FAINT);
            $size = $c->fitSize($name, 74, self::WIDTH - 420, 28);
            $c->textCentered($mid, 452 + 18 + $size, $name, $size, Palette::PAPER_INK, true);
            $line = min(self::WIDTH - 420, $c->textWidth($name, $size) + 120);
            $c->rect($mid - intdiv($line, 2), 452 + 18 + $size + 22, $line, 3, Palette::PAPER_GOLD);
        }

        $c->textCentered($mid, 640, 'IQ', 46, Palette::PAPER_GOLD, true);
        $c->textCentered($mid, 872, (string) $iq, 260, Palette::PAPER_INK, true);

        $c->textCentered($mid, 952, 'Выше, чем у ' . $percentile . '% людей', 52, Palette::PAPER_INK, true);
        $c->textCentered($mid, 1012, 'Уровень: ' . $level, 42, Palette::PAPER_MUTED);

        $date = $finishedAt->setTimezone(new DateTimeZone('Europe/Moscow'))->format('d.m.Y');
        $c->textCentered($mid, 1084, 'Дата прохождения: ' . $date, 34, Palette::PAPER_MUTED);
        $c->textCentered($mid, 1130, $this->host, 28, Palette::PAPER_FAINT);
        return $c->jpeg(86);
    }

    public function render(int $iq, int $percentile, string $level, DateTimeImmutable $finishedAt, string $name = ''): string
    {
        return PdfWriter::jpegPage($this->renderJpeg($iq, $percentile, $level, $finishedAt, $name), self::WIDTH, self::HEIGHT);
    }
}
