<?php

declare(strict_types=1);

namespace Iq\Result;

/**
 * Известные исторические личности с «народными» оценками IQ.
 *
 * Это не измерения: числа — популярные ретроспективные оценки, которые широко
 * тиражируются (в том числе по работе Кокса 1926 года и разнообразным спискам).
 * Их нельзя проверить тестом, поэтому показывать их нужно как ориентир для
 * сравнения, а не как факт о конкретном человеке.
 */
final class Figures
{
    public const int MAX_DISTANCE = 15;

    /**
     * Охват: от «массовых» фигур около 90–110 до гениев за 180.
     * Набор отсортирован по IQ для удобства чтения, но порядок на результат не влияет.
     *
     * @var list<array{slug: string, name: string, years: string, field: string, iq: int}>
     */
    private const PEOPLE = [
        ['slug' => 'gogol', 'name' => 'Николай Гоголь', 'years' => '1809–1852', 'field' => 'писатель', 'iq' => 120],
        ['slug' => 'rembrandt', 'name' => 'Рембрандт', 'years' => '1606–1669', 'field' => 'художник', 'iq' => 120],
        ['slug' => 'rachmaninoff', 'name' => 'Сергей Рахманинов', 'years' => '1873–1943', 'field' => 'композитор', 'iq' => 120],
        ['slug' => 'chekhov', 'name' => 'Антон Чехов', 'years' => '1860–1904', 'field' => 'писатель', 'iq' => 125],
        ['slug' => 'pavlov', 'name' => 'Иван Павлов', 'years' => '1849–1936', 'field' => 'физиолог', 'iq' => 125],
        ['slug' => 'tchaikovsky', 'name' => 'Пётр Чайковский', 'years' => '1840–1893', 'field' => 'композитор', 'iq' => 125],
        ['slug' => 'lincoln', 'name' => 'Абрахам Линкольн', 'years' => '1809–1865', 'field' => 'политик', 'iq' => 125],
        ['slug' => 'picasso', 'name' => 'Пабло Пикассо', 'years' => '1881–1973', 'field' => 'художник', 'iq' => 125],
        ['slug' => 'bach', 'name' => 'Иоганн Себастьян Бах', 'years' => '1685–1750', 'field' => 'композитор', 'iq' => 130],
        ['slug' => 'chopin', 'name' => 'Фредерик Шопен', 'years' => '1810–1849', 'field' => 'композитор', 'iq' => 130],
        ['slug' => 'dostoevsky', 'name' => 'Фёдор Достоевский', 'years' => '1821–1881', 'field' => 'писатель', 'iq' => 130],
        ['slug' => 'lobachevsky', 'name' => 'Николай Лобачевский', 'years' => '1792–1856', 'field' => 'математик', 'iq' => 130],
        ['slug' => 'catherine2', 'name' => 'Екатерина II', 'years' => '1729–1796', 'field' => 'императрица', 'iq' => 130],
        ['slug' => 'napoleon', 'name' => 'Наполеон Бонапарт', 'years' => '1769–1821', 'field' => 'полководец', 'iq' => 135],
        ['slug' => 'lermontov', 'name' => 'Михаил Лермонтов', 'years' => '1814–1841', 'field' => 'поэт', 'iq' => 135],
        ['slug' => 'churchill', 'name' => 'Уинстон Черчилль', 'years' => '1874–1965', 'field' => 'политик', 'iq' => 135],
        ['slug' => 'beethoven', 'name' => 'Людвиг ван Бетховен', 'years' => '1770–1827', 'field' => 'композитор', 'iq' => 140],
        ['slug' => 'mendeleev', 'name' => 'Дмитрий Менделеев', 'years' => '1834–1907', 'field' => 'учёный', 'iq' => 140],
        ['slug' => 'capablanca', 'name' => 'Хосе Рауль Капабланка', 'years' => '1888–1942', 'field' => 'шахматист', 'iq' => 140],
        ['slug' => 'pushkin', 'name' => 'Александр Пушкин', 'years' => '1799–1837', 'field' => 'поэт', 'iq' => 145],
        ['slug' => 'michelangelo', 'name' => 'Микеланджело', 'years' => '1475–1564', 'field' => 'скульптор', 'iq' => 145],
        ['slug' => 'tolstoy', 'name' => 'Лев Толстой', 'years' => '1828–1910', 'field' => 'писатель', 'iq' => 150],
        ['slug' => 'kovalevskaya', 'name' => 'Софья Ковалевская', 'years' => '1850–1891', 'field' => 'математик', 'iq' => 150],
        ['slug' => 'lomonosov', 'name' => 'Михаил Ломоносов', 'years' => '1711–1765', 'field' => 'учёный', 'iq' => 150],
        ['slug' => 'darwin', 'name' => 'Чарльз Дарвин', 'years' => '1809–1882', 'field' => 'учёный', 'iq' => 150],
        ['slug' => 'curie', 'name' => 'Мария Склодовская-Кюри', 'years' => '1867–1934', 'field' => 'учёная', 'iq' => 155],
        ['slug' => 'galileo', 'name' => 'Галилео Галилей', 'years' => '1564–1642', 'field' => 'учёный', 'iq' => 155],
        ['slug' => 'shakespeare', 'name' => 'Уильям Шекспир', 'years' => '1564–1616', 'field' => 'драматург', 'iq' => 155],
        ['slug' => 'einstein', 'name' => 'Альберт Эйнштейн', 'years' => '1879–1955', 'field' => 'учёный', 'iq' => 160],
        ['slug' => 'tesla', 'name' => 'Никола Тесла', 'years' => '1856–1943', 'field' => 'изобретатель', 'iq' => 160],
        ['slug' => 'mozart', 'name' => 'Вольфганг Амадей Моцарт', 'years' => '1756–1791', 'field' => 'композитор', 'iq' => 165],
        ['slug' => 'euler', 'name' => 'Леонард Эйлер', 'years' => '1707–1783', 'field' => 'математик', 'iq' => 165],
        ['slug' => 'gauss', 'name' => 'Карл Фридрих Гаусс', 'years' => '1777–1855', 'field' => 'математик', 'iq' => 170],
        ['slug' => 'franklin', 'name' => 'Бенджамин Франклин', 'years' => '1706–1790', 'field' => 'учёный', 'iq' => 175],
        ['slug' => 'ramanujan', 'name' => 'Сриниваса Рамануджан', 'years' => '1887–1920', 'field' => 'математик', 'iq' => 175],
        ['slug' => 'leonardo', 'name' => 'Леонардо да Винчи', 'years' => '1452–1519', 'field' => 'художник', 'iq' => 180],
        ['slug' => 'goethe', 'name' => 'Иоганн Вольфганг Гёте', 'years' => '1749–1832', 'field' => 'писатель', 'iq' => 185],
        ['slug' => 'fischer', 'name' => 'Роберт Фишер', 'years' => '1943–2008', 'field' => 'шахматист', 'iq' => 187],
        ['slug' => 'newton', 'name' => 'Исаак Ньютон', 'years' => '1643–1727', 'field' => 'учёный', 'iq' => 190],
        ['slug' => 'pascal', 'name' => 'Блез Паскаль', 'years' => '1623–1662', 'field' => 'учёный', 'iq' => 195],
    ];

    /**
     * Слаги, для которых в сборке лежит портрет web/public/figures/<slug>.webp.
     * Список статичный (без обращения к диску на каждый запрос); тест сверяет его с файлами.
     *
     * @var list<string>
     */
    public const array PORTRAITS = ['bach', 'beethoven', 'capablanca', 'catherine2', 'chekhov', 'chopin', 'churchill', 'curie', 'darwin', 'dostoevsky', 'einstein', 'euler', 'fischer', 'franklin', 'galileo', 'gauss', 'goethe', 'gogol', 'kovalevskaya', 'leonardo', 'lermontov', 'lincoln', 'lobachevsky', 'lomonosov', 'mendeleev', 'michelangelo', 'mozart', 'napoleon', 'newton', 'pascal', 'pavlov', 'picasso', 'pushkin', 'rachmaninoff', 'ramanujan', 'rembrandt', 'shakespeare', 'tchaikovsky', 'tesla', 'tolstoy'];

    /**
     * Случайные (но стабильные для сессии) личности из тех, кто не дальше 15 пунктов от IQ.
     *
     * Порядок выбора задаёт хеш «сид + имя»: при перезагрузке страницы набор тот же, у другой
     * сессии (повторное прохождение) — другие лица. Итоговый список отсортирован по IQ.
     *
     * @return list<array{name: string, years: string, field: string, iq: int, portrait: string|null}>
     */
    public static function pick(int $iq, string $seed, int $n = 3): array
    {
        if ($n <= 0) {
            return [];
        }

        // Дальше 15 пунктов «рядом» уже неправда: лучше не показать никого, чем притянуть сравнение.
        $eligible = array_values(array_filter(self::PEOPLE, static fn (array $p): bool => abs($p['iq'] - $iq) <= self::MAX_DISTANCE));
        usort(
            $eligible,
            static fn (array $a, array $b): int => [hash('sha256', $seed . '|' . $a['slug']), $a['slug']]
                <=> [hash('sha256', $seed . '|' . $b['slug']), $b['slug']],
        );
        $top = array_slice($eligible, 0, $n);

        usort(
            $top,
            static fn (array $a, array $b): int => [$a['iq'], $a['name']] <=> [$b['iq'], $b['name']],
        );

        return array_map(self::present(...), $top);
    }

    /** @return list<array{name: string, years: string, field: string, iq: int, portrait: string|null}> */
    public static function all(): array
    {
        $out = [];
        foreach (self::PEOPLE as $p) {
            $out[] = self::present($p);
        }

        return $out;
    }

    /** @return list<string> */
    public static function slugs(): array
    {
        return array_column(self::PEOPLE, 'slug');
    }

    /**
     * Публичный вид записи: слаг наружу не отдаём, только путь к портрету (если он есть).
     *
     * @param array{slug: string, name: string, years: string, field: string, iq: int} $p
     * @return array{name: string, years: string, field: string, iq: int, portrait: string|null}
     */
    private static function present(array $p): array
    {
        return [
            'name' => $p['name'],
            'years' => $p['years'],
            'field' => $p['field'],
            'iq' => $p['iq'],
            'portrait' => in_array($p['slug'], self::PORTRAITS, true) ? '/figures/' . $p['slug'] . '.webp' : null,
        ];
    }
}
