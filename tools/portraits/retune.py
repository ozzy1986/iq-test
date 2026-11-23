"""Ручная подгонка кадрирования в manifest.json (crop = [cx, cy, side]); значения подобраны по контактному листу."""
import json
from pathlib import Path

p = Path(__file__).resolve().parent / 'manifest.json'
m = json.loads(p.read_text(encoding='utf-8'))
CROPS = {
    'gogol': [0.5, 0.36, 0.58], 'chekhov': [0.5, 0.27, 0.45], 'picasso': [0.5, 0.42, 1.0],
    'tchaikovsky': [0.5, 0.3, 0.55], 'napoleon': [0.5, 0.205, 0.32], 'michelangelo': [0.5, 0.4, 1.0],
    'tolstoy': [0.5, 0.27, 0.5], 'darwin': [0.5, 0.28, 0.55], 'leonardo': [0.4, 0.42, 0.85],
    'mozart': [0.6, 0.42, 0.95],
}
for slug, crop in CROPS.items():
    m[slug]['crop'] = crop
p.write_text(json.dumps(m, ensure_ascii=False, indent=1), encoding='utf-8')
