<?php

declare(strict_types=1);

namespace Iq\Share;

/**
 * Цвета сайта (токены web/src/styles.css) для картинок: менять вместе со стилями.
 * Карточка «поделиться» — ночное небо, как сам сайт. Сертификат — светлая «бумага»: его печатают,
 * тёмная страница залила бы лист краской; тёмно-синий и золото на нём — те же, что в превью на странице результата.
 */
final class Palette
{
    public const string BG = '#060a1c';
    public const string BG_SOFT = '#1a2350';
    public const string SURFACE = '#0e1532';
    public const string BORDER = '#262f5c';
    public const string INK = '#f3f5ff';
    public const string MUTED = '#b1b9db';
    public const string FAINT = '#9199bf';
    public const string ACCENT = '#a78bfa';
    public const string ACCENT_2 = '#74aaff';
    public const string ACCENT_SOFT = '#241f52';
    public const string NEBULA = '#7c5cff';
    public const string NEBULA_2 = '#3878ff';
    public const string GOLD = '#e8c77a';

    public const string PAPER = '#f7f0df';
    public const string PAPER_LINE = '#d8c79c';
    public const string PAPER_INK = '#1b2450';
    public const string PAPER_MUTED = '#5c6388';
    public const string PAPER_FAINT = '#8389a6';
    public const string PAPER_GOLD = '#b08d45';
}
