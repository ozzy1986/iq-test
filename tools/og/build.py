"""Генерация OG-картинки и иконок сайта (web/public/*). Запуск из корня проекта: python tools/og/build.py

Нужны: Pillow, fonttools, brotli (pip install pillow fonttools brotli) и `npm ci` в web/.
Шрифт — Onest (SIL OFL 1.1, разрешает встраивание в изображения) из npm-пакета @fontsource-variable/onest:
woff2 распаковывается и фиксируется на нужной жирности. Цвета — токены из web/src/styles.css.
"""
from __future__ import annotations

import io
from pathlib import Path

from fontTools.ttLib import TTFont
from fontTools.varLib import instancer
from PIL import Image, ImageDraw, ImageFont

ROOT = Path(__file__).resolve().parents[2]
FONTS = ROOT / "web/node_modules/@fontsource-variable/onest/files"
OUT = ROOT / "web/public"

BG, SURFACE, BORDER = "#f3f5f2", "#ffffff", "#e0e5dd"
INK, MUTED = "#12140f", "#6b7068"
ACCENT, ACCENT_SOFT = "#24457a", "#e1e9f5"

W, H, SS = 1200, 630, 2  # SS — суперсэмплинг для гладких краёв


def font_bytes(subset: str, weight: int) -> bytes:
    font = TTFont(FONTS / f"onest-{subset}-wght-normal.woff2")
    font = instancer.instantiateVariableFont(font, {"wght": weight})
    font.flavor = None
    buf = io.BytesIO()
    font.save(buf)
    return buf.getvalue()


class Face:
    """Кириллица и латиница лежат в разных файлах шрифта; символ берётся из того, где он есть."""

    def __init__(self, size: int, weight: int) -> None:
        self.parts = []
        for subset in ("cyrillic", "latin"):
            data = font_bytes(subset, weight)
            cmap = TTFont(io.BytesIO(data)).getBestCmap()
            self.parts.append((ImageFont.truetype(io.BytesIO(data), size * SS), cmap))

    def pick(self, ch: str) -> ImageFont.FreeTypeFont:
        for font, cmap in self.parts:
            if ord(ch) in cmap:
                return font
        return self.parts[0][0]

    def width(self, text: str) -> float:
        return sum(self.pick(c).getlength(c) for c in text) / SS

    def draw(self, d: ImageDraw.ImageDraw, xy: tuple[float, float], text: str, fill: str) -> None:
        x, y = xy[0] * SS, xy[1] * SS
        for ch in text:
            font = self.pick(ch)
            d.text((x, y), ch, font=font, fill=fill)
            x += font.getlength(ch)


def rr(d: ImageDraw.ImageDraw, box, radius, **kw) -> None:
    d.rounded_rectangle([v * SS for v in box], radius * SS, **kw)


def og() -> None:
    img = Image.new("RGB", (W * SS, H * SS), BG)
    d = ImageDraw.Draw(img)

    # Бренд-знак и название
    rr(d, (72, 64, 128, 120), 14, fill=ACCENT)
    mark = Face(26, 700)
    mark.draw(d, (72 + (56 - mark.width("IQ")) / 2, 79), "IQ", "#ffffff")
    Face(28, 600).draw(d, (146, 78), "IQ-тест", INK)

    head = Face(72, 700)
    head.draw(d, (72, 196), "Узнайте свой IQ", INK)
    head.draw(d, (72, 282), "за 15 минут", ACCENT)

    Face(36, 500).draw(d, (72, 408), "30 заданий · результат сразу", MUTED)
    Face(30, 600).draw(d, (72, 530), "iq.ozzy1986.com", ACCENT)

    # Карточка-матрица 3x3 с пропуском: узнаваемый тип заданий теста
    rr(d, (700, 96, 1128, 534), 32, fill=SURFACE, outline=BORDER, width=2 * SS)
    x0, y0, cell, gap = 740, 136, 108, 12
    for r in range(3):
        for c in range(3):
            bx, by = x0 + c * (cell + gap), y0 + r * (cell + gap)
            rect = (bx, by, bx + cell, by + cell)
            if (r, c) == (2, 2):
                rr(d, rect, 18, fill=ACCENT)
                q = Face(64, 700)
                q.draw(d, (bx + (cell - q.width("?")) / 2, by + 16), "?", "#ffffff")
                continue
            rr(d, rect, 18, fill=ACCENT_SOFT)
            cx, cy = bx + cell / 2, by + cell / 2
            shape, size = (r + c) % 3, 18 + 8 * r
            fill = ACCENT if (r + 2 * c) % 2 == 0 else "#7f9acb"
            if shape == 0:
                d.ellipse([(cx - size) * SS, (cy - size) * SS, (cx + size) * SS, (cy + size) * SS], fill=fill)
            elif shape == 1:
                rr(d, (cx - size, cy - size, cx + size, cy + size), 6, fill=fill)
            else:
                d.polygon([(cx * SS, (cy - size - 4) * SS), ((cx + size + 4) * SS, (cy + size) * SS),
                           ((cx - size - 4) * SS, (cy + size) * SS)], fill=fill)

    img = img.resize((W, H), Image.LANCZOS)
    img.quantize(colors=64, method=Image.Quantize.MEDIANCUT, dither=Image.Dither.NONE).save(OUT / "og.png", optimize=True)


def icon_image(size: int, rounded: bool = True) -> Image.Image:
    big = size * 8
    img = Image.new("RGBA", (big, big), (0, 0, 0, 0))
    d = ImageDraw.Draw(img)
    d.rounded_rectangle([0, 0, big - 1, big - 1], round(big * 0.22) if rounded else 0, fill=ACCENT)
    font = ImageFont.truetype(io.BytesIO(font_bytes("latin", 800)), int(big * 0.5))
    box = d.textbbox((0, 0), "IQ", font=font)
    d.text(((big - (box[2] - box[0])) / 2 - box[0], (big - (box[3] - box[1])) / 2 - box[1]), "IQ", font=font, fill="#ffffff")
    return img.resize((size, size), Image.LANCZOS)


def icons() -> None:
    icon_image(180, rounded=False).convert("RGB").save(OUT / "apple-touch-icon.png", optimize=True)  # iOS скругляет сам
    icon_image(48).save(OUT / "favicon.ico", sizes=[(16, 16), (32, 32), (48, 48)])
    icon_image(192).save(OUT / "icon-192.png", optimize=True)
    icon_image(512).save(OUT / "icon-512.png", optimize=True)


if __name__ == "__main__":
    OUT.mkdir(parents=True, exist_ok=True)
    og()
    icons()
