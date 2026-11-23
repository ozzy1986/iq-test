"""Портреты исторических личностей: скачивание с Wikimedia Commons и единая стилизация.

  python -X utf8 tools/portraits/process.py download   # raw/<slug>.jpg (миниатюра до 1200 px по ширине)
  python -X utf8 tools/portraits/process.py build      # web/public/figures/<slug>.webp + portraitCredits.ts + список слагов
  python -X utf8 tools/portraits/process.py sheet      # raw/_sheet.png — контактный лист для проверки кадрирования

manifest.json: slug -> {name, file, page, license, author, crop: [cx, cy, side]}.
crop — центр кадра в долях ширины/высоты исходника и сторона квадрата в долях ширины (голова и плечи).
В манифест попадают только файлы со свободной лицензией (PD / CC0 / CC BY / CC BY-SA).
"""
import io
import json
import random
import sys
import time
import urllib.parse
import urllib.request
from pathlib import Path

from PIL import Image, ImageFilter, ImageOps

HERE = Path(__file__).resolve().parent
ROOT = HERE.parent.parent
RAW = HERE / 'raw'
OUT = ROOT / 'web' / 'public' / 'figures'
CREDITS = ROOT / 'web' / 'src' / 'result' / 'portraitCredits.ts'
UA = 'iq-test-portraits/1.0 (portrait tooling script)'
SIZE = 192
# Дуотон в цвете акцента сайта (--accent #24457a): тени — глубокий синий, света — холодный белый.
SHADOW = (14, 26, 52)
LIGHT = (240, 245, 252)
QUALITY = 62


def manifest() -> dict:
    return json.loads((HERE / 'manifest.json').read_text(encoding='utf-8'))


def fetch(url: str) -> bytes:
    for wait in (30, 90, 180, 0):
        try:
            time.sleep(4)
            req = urllib.request.Request(url, headers={'User-Agent': UA})
            return urllib.request.urlopen(req, timeout=60).read()
        except Exception:
            if not wait:
                raise
            time.sleep(wait)
    raise RuntimeError('unreachable')


def download() -> None:
    RAW.mkdir(exist_ok=True)
    for slug, m in manifest().items():
        dest = RAW / f'{slug}.jpg'
        if dest.exists():
            continue
        url = 'https://commons.wikimedia.org/wiki/Special:FilePath/' + urllib.parse.quote(m['file']) + '?width=1200'
        Image.open(io.BytesIO(fetch(url))).convert('RGB').save(dest, quality=92)
        print('downloaded', slug)


def crop_square(img: Image.Image, crop: list[float]) -> Image.Image:
    w, h = img.size
    cx, cy, side = crop
    s = side * w
    s = min(s, w, h)  # квадрат не может выйти за пределы изображения
    left = min(max(cx * w - s / 2, 0), w - s)
    top = min(max(cy * h - s / 2, 0), h - s)
    return img.crop((round(left), round(top), round(left + s), round(top + s)))


def stylize(img: Image.Image, slug: str) -> Image.Image:
    img = img.resize((SIZE, SIZE), Image.LANCZOS)
    g = ImageOps.grayscale(img)
    g = ImageOps.autocontrast(g, cutoff=2)
    g = g.filter(ImageFilter.UnsharpMask(radius=1.2, percent=60, threshold=2))
    # Подъём контраста S-образной кривой: «плакатный» чёрно-белый вид.
    lut = [round(255 * (0.5 + 0.5 * ((2 * (i / 255) - 1) * 1.0) ** 3 * 0.35 + (i / 255 - 0.5) * 0.65)) for i in range(256)]
    g = g.point([min(255, max(0, v)) for v in lut])
    # Лёгкое зерно, детерминированное по слагу (сборка воспроизводима).
    rnd = random.Random(slug)
    px = g.load()
    for y in range(SIZE):
        for x in range(SIZE):
            px[x, y] = min(255, max(0, px[x, y] + rnd.randint(-9, 9)))
    return ImageOps.colorize(g, black=SHADOW, white=LIGHT)


def build() -> None:
    OUT.mkdir(parents=True, exist_ok=True)
    m = manifest()
    credits = {}
    sizes = []
    for slug, e in m.items():
        src = RAW / f'{slug}.jpg'
        if not src.exists():
            print('no raw for', slug)
            continue
        out = stylize(crop_square(Image.open(src).convert('RGB'), e['crop']), slug)
        dest = OUT / f'{slug}.webp'
        out.save(dest, 'WEBP', quality=QUALITY, method=6)
        sizes.append(dest.stat().st_size)
        credits[f'/figures/{slug}.webp'] = {'author': e['author'], 'license': e['license'], 'url': e['page']}
    lines = [
        '// Сгенерировано tools/portraits/process.py из manifest.json — не править вручную.',
        'export type PortraitCredit = { author: string; license: string; url: string }',
        '',
        'export const PORTRAIT_CREDITS: Record<string, PortraitCredit> = ' + json.dumps(credits, ensure_ascii=False, indent=2) + '',
        '',
    ]
    CREDITS.write_text('\n'.join(lines), encoding='utf-8')
    print(len(sizes), 'portraits; bytes min/avg/max', min(sizes), sum(sizes) // len(sizes), max(sizes))
    print('PORTRAITS = [' + ', '.join(f"'{s}'" for s in sorted(credits_slugs(credits))) + ']')


def credits_slugs(credits: dict) -> list[str]:
    return [k.removeprefix('/figures/').removesuffix('.webp') for k in credits]


def sheet() -> None:
    m = manifest()
    cell = 200
    cols = 8
    rows = (len(m) + cols - 1) // cols
    canvas = Image.new('RGB', (cols * cell, rows * cell), 'white')
    for i, (slug, e) in enumerate(m.items()):
        src = RAW / f'{slug}.jpg'
        if not src.exists():
            continue
        tile = crop_square(Image.open(src).convert('RGB'), e['crop']).resize((cell - 4, cell - 4))
        canvas.paste(tile, ((i % cols) * cell + 2, (i // cols) * cell + 2))
    canvas.save(RAW / '_sheet.png')


if __name__ == '__main__':
    {'download': download, 'build': build, 'sheet': sheet}[sys.argv[1]]()
