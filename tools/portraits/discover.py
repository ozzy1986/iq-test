"""Подбор кандидатов: главное изображение статьи en.wikipedia + проверка лицензии на Commons.

Результат — candidates.json (проверяется человеком/ведущим и переносится в manifest.json).
"""
import json
import re
import sys
import time
import urllib.parse
import urllib.request

UA = 'iq-test-portraits/1.0 (portrait tooling script)'

PEOPLE = {
    'gogol': 'Nikolai Gogol', 'rembrandt': 'Rembrandt', 'rachmaninoff': 'Sergei Rachmaninoff', 'chekhov': 'Anton Chekhov',
    'pavlov': 'Ivan Pavlov', 'tchaikovsky': 'Pyotr Ilyich Tchaikovsky', 'lincoln': 'Abraham Lincoln', 'picasso': 'Pablo Picasso',
    'bach': 'Johann Sebastian Bach', 'chopin': 'Frédéric Chopin', 'dostoevsky': 'Fyodor Dostoevsky',
    'lobachevsky': 'Nikolai Lobachevsky', 'catherine2': 'Catherine the Great', 'napoleon': 'Napoleon',
    'lermontov': 'Mikhail Lermontov', 'churchill': 'Winston Churchill', 'beethoven': 'Ludwig van Beethoven',
    'mendeleev': 'Dmitri Mendeleev', 'capablanca': 'José Raúl Capablanca', 'pushkin': 'Alexander Pushkin',
    'michelangelo': 'Michelangelo', 'tolstoy': 'Leo Tolstoy', 'kovalevskaya': 'Sofya Kovalevskaya',
    'lomonosov': 'Mikhail Lomonosov', 'darwin': 'Charles Darwin', 'curie': 'Marie Curie', 'galileo': 'Galileo Galilei',
    'shakespeare': 'William Shakespeare', 'einstein': 'Albert Einstein', 'tesla': 'Nikola Tesla',
    'mozart': 'Wolfgang Amadeus Mozart', 'euler': 'Leonhard Euler', 'gauss': 'Carl Friedrich Gauss',
    'franklin': 'Benjamin Franklin', 'ramanujan': 'Srinivasa Ramanujan', 'leonardo': 'Leonardo da Vinci',
    'goethe': 'Johann Wolfgang von Goethe', 'fischer': 'Bobby Fischer', 'newton': 'Isaac Newton', 'pascal': 'Blaise Pascal',
}


def get(url):
    req = urllib.request.Request(url, headers={'User-Agent': UA})
    for wait in (5, 15, 40, 90, 0):
        try:
            time.sleep(1.5)
            return json.load(urllib.request.urlopen(req, timeout=30))
        except (urllib.error.HTTPError, urllib.error.URLError) as e:
            # Commons ограничивает частоту запросов: ждём и повторяем
            if not wait:
                raise
            time.sleep(wait)


def main():
    try:
        with open('candidates.json', encoding='utf-8') as f:
            out = json.load(f)
    except FileNotFoundError:
        out = {}
    for slug, title in PEOPLE.items():
        if slug in out:
            continue
        q = 'https://en.wikipedia.org/w/api.php?' + urllib.parse.urlencode(
            {'action': 'query', 'titles': title, 'prop': 'pageimages', 'piprop': 'name', 'redirects': 1, 'format': 'json'})
        pg = next(iter(get(q)['query']['pages'].values()))
        fn = pg.get('pageimage')
        if not fn:
            out[slug] = None
            print(slug, 'NO IMAGE')
            continue
        q = 'https://commons.wikimedia.org/w/api.php?' + urllib.parse.urlencode(
            {'action': 'query', 'titles': 'File:' + fn, 'prop': 'imageinfo', 'iiprop': 'url|size|extmetadata', 'format': 'json'})
        page = next(iter(get(q)['query']['pages'].values()))
        ii = page.get('imageinfo', [{}])[0]
        m = ii.get('extmetadata', {})
        lic = m.get('LicenseShortName', {}).get('value')
        au = re.sub('<[^>]+>', '', m.get('Artist', {}).get('value', ''))[:80]
        out[slug] = {'file': fn, 'url': ii.get('url'), 'w': ii.get('width'), 'h': ii.get('height'),
                     'license': lic, 'author': au, 'page': ii.get('descriptionurl')}
        print(slug, '|', fn, '|', lic, '|', au, '|', ii.get('width'), ii.get('height'))
        sys.stdout.flush()
        with open('candidates.json', 'w', encoding='utf-8') as f:
            json.dump(out, f, ensure_ascii=False, indent=1)


main()
