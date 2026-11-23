"""
Собирает шрифт сайта из @fontsource-variable/onest: только то, что реально есть на страницах, и только веса 400-600.
Готовые файлы лежат в web/src/fonts и подключаются из styles.css; перегенерировать нужно только при смене набора символов:

    pip install fonttools brotli
    python web/scripts/subset-fonts.py

Зачем: fontsource отдаёт 7 файлов (95 КБ на первом экране: latin + latin-ext ради «₽» + symbols ради стрелок + cyrillic),
а после подмножества на первом экране грузятся два небольших файла (latin и cyrillic), и оба идут через preload.
Лицензия Onest (OFL) подмножества разрешает.
"""
from pathlib import Path

from fontTools import subset
from fontTools.ttLib import TTFont
from fontTools.varLib import instancer

ROOT = Path(__file__).resolve().parents[1]
SRC = ROOT / 'node_modules/@fontsource-variable/onest/files/onest-{}-wght-normal.woff2'
OUT = ROOT / 'src/fonts'
OUT.mkdir(parents=True, exist_ok=True)

ASCII = list(range(0x20, 0x7F))
# § © « » ° ± ² · × и типографика: тире, многоточие, кавычки, минус, ₽, стрелки, галочка (в другом файле — см. EXTRA).
LATIN = ASCII + [0xA0, 0xA7, 0xA9, 0xAB, 0xB0, 0xB1, 0xB2, 0xB7, 0xBB, 0xD7, 0x2013, 0x2014, 0x2018, 0x2019, 0x201C, 0x201D, 0x2022, 0x2026, 0x2212]
CYRILLIC = list(range(0x400, 0x460)) + [0x490, 0x491, 0x2116]
# «₽» лежит в latin-ext, стрелки и галочка — в symbols; файлы крошечные и грузятся только если символ есть на странице.
EXTRA = {'currency': ('latin-ext', [0x20BD]), 'symbols': ('symbols', [0x2190, 0x2191, 0x2192, 0x2193, 0x2713])}


def build(src: str, unicodes: list[int], name: str) -> None:
    font = TTFont(str(SRC).format(src))
    font = instancer.instantiateVariableFont(font, {'wght': (400, 600)})
    opts = subset.Options()
    opts.flavor = 'woff2'
    opts.layout_features = ['kern', 'liga', 'calt', 'ccmp', 'locl', 'mark', 'mkmk']
    opts.notdef_outline = True
    opts.hinting = False
    sub = subset.Subsetter(opts)
    sub.populate(unicodes=unicodes)
    sub.subset(font)
    path = OUT / f'onest-{name}.woff2'
    font.flavor = 'woff2'
    font.save(path)
    print(path.name, path.stat().st_size)


build('latin', LATIN, 'latin')
build('cyrillic', CYRILLIC, 'cyrillic')
for name, (src, codes) in EXTRA.items():
    build(src, codes, name)
