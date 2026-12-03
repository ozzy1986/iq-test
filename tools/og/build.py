"""Генерация OG-картинки и иконок сайта (web/public/*). Запуск из корня проекта: python tools/og/build.py

Нужны: Pillow, fonttools, brotli (pip install pillow fonttools brotli) и `npm ci` в web/.
Шрифт — Onest (SIL OFL 1.1, разрешает встраивание в изображения) из npm-пакета @fontsource-variable/onest:
woff2 распаковывается и фиксируется на нужной жирности. Цвета — токены из web/src/styles.css.
"""
from __future__ import annotations

import io
import random
from pathlib import Path

from fontTools.ttLib import TTFont
from fontTools.varLib import instancer
from PIL import Image, ImageColor, ImageDraw, ImageFont, ImageOps

ROOT = Path(__file__).resolve().parents[2]
FONTS = ROOT / "web/node_modules/@fontsource-variable/onest/files"
OUT = ROOT / "web/public"

# Ночное небо: те же токены, что в web/src/styles.css и app/src/Share/Palette.php.
BG, SURFACE, CELL, BORDER = "#060a1c", "#0b1130", "#131b3f", "#2a3468"
INK, MUTED, FAINT = "#f3f5ff", "#b1b9db", "#9199bf"
ACCENT, ACCENT_2 = "#b9a0ff", "#74aaff"
NEBULA, NEBULA_2 = "#7c5cff", "#3878ff"
# Звезда знака: четыре кубические кривые Безье в квадрате 24×24 (web/src/brand.tsx, STAR).
STAR = [((12, 0), (12.9, 7.3), (16.7, 11.1), (24, 12)), ((24, 12), (16.7, 12.9), (12.9, 16.7), (12, 24)),
        ((12, 24), (11.1, 16.7), (7.3, 12.9), (0, 12)), ((0, 12), (7.3, 11.1), (11.1, 7.3), (12, 0))]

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


def rgb(color: str, alpha: float = 1.0) -> tuple[int, int, int, int]:
    return (*ImageColor.getrgb(color), round(255 * alpha))


def glow(img: Image.Image, cx: float, cy: float, radius: float, color: str, strength: float) -> None:
    """Мягкое пятно света (туманность): яркость плавно спадает от центра к краю. Координаты — в пикселях img."""
    size = max(2, round(2 * radius))
    fall = ImageOps.invert(Image.radial_gradient("L")).resize((size, size), Image.BICUBIC)
    mask = fall.point(lambda v: round(255 * strength * (v / 255) ** 2 * (3 - 2 * v / 255)))
    layer = Image.new("RGBA", img.size, (0, 0, 0, 0))
    layer.paste(Image.new("RGBA", (size, size), rgb(color)), (round(cx - radius), round(cy - radius)), mask)
    img.alpha_composite(layer)


def star(d: ImageDraw.ImageDraw, cx: float, cy: float, r: float, fill) -> None:
    """Четырёхлучевая звезда знака с центром в точке и «радиусом» r (в пикселях холста)."""
    pts = []
    for a, b, c, e in STAR:
        for i in range(12):
            t = i / 12
            u = 1 - t
            pts.append(tuple((cx, cy)[k] + (u**3 * a[k] + 3 * u * u * t * b[k] + 3 * u * t * t * c[k] + t**3 * e[k] - 12) * r / 12
                             for k in (0, 1)))
    d.polygon(pts, fill=fill)


def mark(d: ImageDraw.ImageDraw, x: float, y: float, size: float, dots: str, accent: str) -> None:
    """Знак бренда: сетка 3×3 из точек, на месте девятой — звезда. x, y — левый верхний угол, в пикселях холста."""
    unit = size / 32
    for row, gy in enumerate((6, 16, 26)):
        for col, gx in enumerate((6, 16, 26)):
            cx, cy = x + gx * unit, y + gy * unit
            if (row, col) == (2, 2):
                star(d, cx, cy, 7.4 * unit, accent)
            else:
                r = 2.7 * unit
                d.ellipse([cx - r, cy - r, cx + r, cy + r], fill=rgb(dots, 1 - 0.14 * (row + col)))


def sky(img: Image.Image, count: int, seed: int) -> None:
    """Звёзды: положение и яркость — от seed, картинка каждый раз одна и та же."""
    rnd = random.Random(seed)
    layer = Image.new("RGBA", img.size, (0, 0, 0, 0))
    d = ImageDraw.Draw(layer)
    for _ in range(count):
        x, y = rnd.random() * img.width, rnd.random() * img.height
        r = (0.6 + 1.6 * rnd.random() ** 3) * img.width / 1200
        d.ellipse([x - r, y - r, x + r, y + r], fill=(255, 255, 255, round(255 * (0.25 + 0.6 * rnd.random()))))
    img.alpha_composite(layer)


def og() -> None:
    img = Image.new("RGBA", (W * SS, H * SS), rgb(BG))
    glow(img, 250 * SS, 180 * SS, 640 * SS, NEBULA, 0.5)
    glow(img, 1180 * SS, 700 * SS, 520 * SS, NEBULA_2, 0.34)
    sky(img, 170, 7)
    d = ImageDraw.Draw(img)

    # Бренд-знак и название
    mark(d, 70 * SS, 58 * SS, 60 * SS, INK, ACCENT)
    Face(32, 600).draw(d, (146, 68), "IQ-тест", INK)

    # Левая колонка — до 640 px: правее стоит матрица.
    head = Face(70, 700)
    head.draw(d, (72, 186), "Узнайте свой ", INK)
    head.draw(d, (72 + head.width("Узнайте свой "), 186), "IQ", ACCENT)
    Face(44, 600).draw(d, (72, 286), "сразу и бесплатно", ACCENT_2)

    info = Face(32, 500)
    info.draw(d, (72, 392), "30 заданий · 15 минут", MUTED)
    info.draw(d, (72, 436), "без регистрации", MUTED)
    Face(30, 600).draw(d, (72, 524), "iq.ozzy1986.com", FAINT)

    # Матрица 3x3: узнаваемый тип заданий теста и сам знак бренда — на месте пропуска загорается звезда
    glow(img, 914 * SS, 315 * SS, 330 * SS, NEBULA, 0.42)
    d = ImageDraw.Draw(img)
    rr(d, (700, 96, 1128, 534), 36, fill=SURFACE, outline=BORDER, width=2 * SS)
    x0, y0, cell, gap = 740, 136, 108, 12
    for r in range(3):
        for c in range(3):
            bx, by = x0 + c * (cell + gap), y0 + r * (cell + gap)
            rect = (bx, by, bx + cell, by + cell)
            cx, cy = bx + cell / 2, by + cell / 2
            if (r, c) == (2, 2):
                rr(d, rect, 18, fill="#241f52", outline=ACCENT, width=2 * SS)
                glow(img, cx * SS, cy * SS, 70 * SS, ACCENT, 0.55)
                d = ImageDraw.Draw(img)
                star(d, cx * SS, cy * SS, 34 * SS, INK)
                continue
            rr(d, rect, 18, fill=CELL, outline=BORDER, width=SS)
            shape, size = (r + c) % 3, 18 + 8 * r
            fill = INK if (r + 2 * c) % 2 == 0 else ACCENT
            if shape == 0:
                d.ellipse([(cx - size) * SS, (cy - size) * SS, (cx + size) * SS, (cy + size) * SS], fill=fill)
            elif shape == 1:
                rr(d, (cx - size, cy - size, cx + size, cy + size), 6, fill=fill)
            else:
                d.polygon([(cx * SS, (cy - size - 4) * SS), ((cx + size + 4) * SS, (cy + size) * SS),
                           ((cx - size - 4) * SS, (cy + size) * SS)], fill=fill)

    # Плавные переходы неба не переживают палитру в 64 цвета (полосы), поэтому PNG полноцветный.
    img.convert("RGB").resize((W, H), Image.LANCZOS).save(OUT / "og.png", optimize=True)


def icon_image(size: int, rounded: bool = True) -> Image.Image:
    big = size * 8
    img = Image.new("RGBA", (big, big), rgb("#0a0f2c"))
    glow(img, big * 0.3, big * 0.2, big * 0.9, NEBULA, 0.55)
    glow(img, big * 0.95, big * 1.0, big * 0.6, NEBULA_2, 0.35)
    mark(ImageDraw.Draw(img), big * 0.17, big * 0.17, big * 0.66, INK, ACCENT)
    if rounded:
        mask = Image.new("L", (big, big), 0)
        ImageDraw.Draw(mask).rounded_rectangle([0, 0, big - 1, big - 1], round(big * 0.22), fill=255)
        img.putalpha(mask)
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
