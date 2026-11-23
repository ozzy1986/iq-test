"""Разовая заготовка manifest.json из candidates.json (результат discover.py) со слагами и именами из Figures.php.

Кадрирование (crop) затем подгоняется вручную по контактному листу (process.py sheet).
Повторный запуск перезапишет manifest.json, поэтому после ручной правки crop его не запускать.
"""
import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent.parent
HERE = Path(__file__).resolve().parent

candidates = json.loads((HERE / 'candidates.json').read_text(encoding='utf-8'))
php = (ROOT / 'app' / 'src' / 'Result' / 'Figures.php').read_text(encoding='utf-8')
names = {m.group(1): m.group(2) for m in re.finditer(r"'slug' => '(\w+)', 'name' => '([^']+)'", php)}

out = {}
for slug, v in candidates.items():
    if not v:
        continue
    author = re.sub(r'\s+', ' ', v['author']).strip()
    author = author.replace('Unknown authorUnknown author', 'Unknown author')
    author = re.sub(r'^Original:\s*', '', author) or 'Unknown author'
    out[slug] = {'name': names[slug], 'file': v['file'], 'page': v['page'], 'license': v['license'],
                 'author': author, 'crop': [0.5, 0.3, 0.7]}
(HERE / 'manifest.json').write_text(json.dumps(out, ensure_ascii=False, indent=1), encoding='utf-8')
print(len(out))
