<?php

declare(strict_types=1);

namespace Iq\Test;

/**
 * Банк вербальных и логических заданий (перенос app/bank.py).
 *
 * Каждое задание получает Rng и возвращает формулировку, варианты, индекс верного и пояснение.
 * Числа и имена подставляются случайно, поэтому одна и та же задача выглядит по-разному.
 * Новые вербальные задания добавлять в конец банка: их индекс входит в имя kind для калибровки.
 *
 * @phpstan-type Item array{prompt: string, options: list<string>, correct: int, explain: string}
 */
final class Bank
{
    /**
     * Вербальные задания: [сложность, формулировка, варианты, верный, пояснение].
     * Публичная только для чтения: по ней тесты сверяют ответы. Новые задания — в конец.
     *
     * @var list<array{int, string, list<string>, string, string}>
     */
    public const array VERBAL = [
        [1, 'Какое слово лишнее?', ['Яблоко', 'Груша', 'Морковь', 'Слива', 'Персик'], 'Морковь',
            'Морковь — овощ, остальные — фрукты.'],
        [1, 'Какое слово лишнее?', ['Стол', 'Стул', 'Шкаф', 'Чашка', 'Диван'], 'Чашка',
            'Чашка — посуда, остальное — мебель.'],
        [1, 'Птица относится к гнезду так же, как собака — к…', ['норе', 'конуре', 'двору', 'цепи', 'берлоге'], 'конуре',
            'Гнездо — жилище птицы, конура — жилище собаки.'],
        [2, 'Книга относится к чтению так же, как вилка — к…', ['кухне', 'еде', 'металлу', 'тарелке', 'ножу'], 'еде',
            'Книга — предмет для чтения, вилка — предмет для еды.'],
        [2, 'Термометр относится к температуре так же, как компас — к…',
            ['северу', 'направлению', 'карте', 'магниту', 'стрелке'], 'направлению',
            'Термометр показывает температуру, компас — направление.'],
        [2, 'Какое слово лишнее?', ['Скрипка', 'Гитара', 'Флейта', 'Арфа', 'Виолончель'], 'Флейта',
            'Флейта — духовой инструмент, остальные — струнные.'],
        [3, 'Какое слово противоположно по смыслу слову «временный»?',
            ['короткий', 'постоянный', 'быстрый', 'старый', 'поздний'], 'постоянный',
            'Временный — существующий недолго, постоянный — не прекращающийся.'],
        [3, 'Глава относится к книге так же, как акт — к…', ['сцене', 'пьесе', 'актёру', 'театру', 'антракту'], 'пьесе',
            'Глава — часть книги, акт — часть пьесы.'],
        [3, 'Какое слово лишнее?', ['Меркурий', 'Венера', 'Луна', 'Марс', 'Юпитер'], 'Луна',
            'Луна — спутник, остальные — планеты.'],
        [4, '«Редко» относится к «часто» так же, как «вкратце» — к…',
            ['кратко', 'подробно', 'быстро', 'ясно', 'вслух'], 'подробно',
            'Первая пара — противоположности; противоположность «вкратце» — «подробно».'],
        [4, 'Какое слово ближе всего по смыслу к слову «лаконичный»?',
            ['краткий', 'строгий', 'блестящий', 'громкий', 'скромный'], 'краткий',
            'Лаконичный — выраженный немногими словами, то есть краткий.'],
        [4, 'Скульптор относится к резцу так же, как хирург — к…',
            ['больнице', 'скальпелю', 'пациенту', 'операции', 'халату'], 'скальпелю',
            'Резец — рабочий инструмент скульптора, скальпель — хирурга.'],
        [5, 'Симптом относится к болезни так же, как улика — к…',
            ['суду', 'преступлению', 'следователю', 'наказанию', 'свидетелю'], 'преступлению',
            'Симптом указывает на болезнь, улика указывает на преступление.'],
        [5, 'Какое слово лишнее?', ['Сонет', 'Баллада', 'Роман', 'Ода', 'Элегия'], 'Роман',
            'Роман — прозаический жанр, остальные — стихотворные.'],
        [5, 'Какое слово ближе всего по смыслу к слову «эфемерный»?',
            ['вечный', 'мимолётный', 'воздушный', 'слабый', 'ложный'], 'мимолётный',
            'Эфемерный — недолговечный, быстро проходящий.'],
    ];

    /** Шаблоны логики по сложности. Порядок важен: выбор идёт через choice по этому списку. */
    private const array LOGIC = [
        1 => ['order3', 'weekday'],
        2 => ['order4', 'pen', 'day_shift'],
        3 => ['machines', 'syllogism', 'socks'],
        4 => ['age', 'lilies', 'tournament'],
        5 => ['liar', 'coins', 'snail'],
    ];

    private const array NAMES = ['Аня', 'Боря', 'Вика', 'Гоша', 'Даша', 'Егор', 'Женя', 'Зоя', 'Илья', 'Катя', 'Лёша', 'Маша'];
    private const array DAYS = ['понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота', 'воскресенье'];
    private const array DAYS_ACC = ['понедельник', 'вторник', 'среду', 'четверг', 'пятницу', 'субботу', 'воскресенье'];

    /**
     * Вербальное задание заданной сложности. Kind — «v{индекс в банке}», по нему калибруется сложность.
     *
     * @return array{kind: string, prompt: string, options: list<string>, correct: int, explain: string}
     */
    public static function verbal(Rng $rng, int $difficulty): array
    {
        $indexes = [];
        foreach (self::VERBAL as $index => $item) {
            if ($item[0] === $difficulty) {
                $indexes[] = $index;
            }
        }
        if ($indexes === []) {
            throw new \InvalidArgumentException("Нет вербальных заданий сложности $difficulty");
        }
        $index = $rng->choice($indexes);
        [, $prompt, $answers, $right, $explain] = self::VERBAL[$index];
        $options = $rng->shuffle($answers);

        return [
            'kind' => "v$index",
            'prompt' => $prompt,
            'options' => $options,
            'correct' => self::indexOf($right, $options),
            'explain' => $explain,
        ];
    }

    /**
     * Логическое задание заданной сложности. Kind — имя шаблона без подчёркивания (order3, weekday, ...).
     *
     * @return array{kind: string, prompt: string, options: list<string>, correct: int, explain: string}
     */
    public static function logic(Rng $rng, int $difficulty): array
    {
        if (! isset(self::LOGIC[$difficulty])) {
            throw new \InvalidArgumentException("Нет логических заданий сложности $difficulty");
        }
        $kind = $rng->choice(self::LOGIC[$difficulty]);
        // kind — то же имя, что в Python (по нему калибруется сложность); метод у day_shift — dayShift.
        $item = match ($kind) {
            'order3' => self::order3($rng),
            'weekday' => self::weekday($rng),
            'order4' => self::order4($rng),
            'pen' => self::pen($rng),
            'day_shift' => self::dayShift($rng),
            'machines' => self::machines($rng),
            'syllogism' => self::syllogism($rng),
            'socks' => self::socks($rng),
            'age' => self::age($rng),
            'lilies' => self::lilies($rng),
            'tournament' => self::tournament($rng),
            'liar' => self::liar($rng),
            'coins' => self::coins($rng),
            'snail' => self::snail($rng),
            default => throw new \LogicException("Нет шаблона $kind"),
        };

        return ['kind' => $kind] + $item;
    }

    /**
     * Варианты-числа: верный и ближайшие правдоподобные ошибки, без повторов. Общий для банка и генератора.
     *
     * @param list<int> $wrong
     * @return array{list<string>, int}
     */
    public static function numericOptions(Rng $rng, int $right, array $wrong, int $n = 5): array
    {
        $pool = [];
        foreach ($wrong as $value) {
            if ($value !== $right && $value > 0 && ! in_array($value, $pool, true)) {
                $pool[] = $value;
            }
        }
        // Если правдоподобных ошибок не хватило, добираем следующими числами после верного.
        $extra = $right + 1;
        while (count($pool) < $n - 1) {
            if (! in_array($extra, $pool, true)) {
                $pool[] = $extra;
            }
            $extra++;
        }
        $options = $rng->shuffle([...array_slice($pool, 0, $n - 1), $right]);

        return [array_map(strval(...), $options), self::indexOf($right, $options)];
    }

    /**
     * @param list<string> $options
     * @return Item
     */
    private static function item(string $prompt, array $options, int $correct, string $explain): array
    {
        return ['prompt' => $prompt, 'options' => $options, 'correct' => $correct, 'explain' => $explain];
    }

    /** @param list<string>|list<int> $items */
    private static function indexOf(string|int $value, array $items): int
    {
        $index = array_search($value, $items, true);
        if (! is_int($index)) {
            throw new \LogicException("Верный вариант «{$value}» не попал в список вариантов");
        }
        return $index;
    }

    /** Первая буква с заглавной, как Python capitalize() для слов в нижнем регистре. */
    private static function capitalize(string $word): string
    {
        return mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($word, 1, null, 'UTF-8');
    }

    /**
     * Дни недели, не совпадающие с верным, плюс верный — в перемешанном виде.
     *
     * @return list<string>
     */
    private static function dayOptions(Rng $rng, string $right): array
    {
        $others = array_values(array_filter(self::DAYS, static fn (string $day): bool => $day !== $right));
        return $rng->shuffle([...$rng->sample($others, 4), $right]);
    }

    /** @return Item */
    private static function order3(Rng $rng): array
    {
        [$a, $b, $c] = $rng->sample(self::NAMES, 3);
        [$word, $top, $bottom] = $rng->choice([
            ['выше', 'выше всех', 'ниже всех'],
            ['старше', 'старше всех', 'младше всех'],
        ]);
        $askTop = $rng->float() < 0.5;
        $asked = $askTop ? $top : $bottom;
        $right = $askTop ? $a : $c;
        $options = [$a, $b, $c, 'Нельзя определить'];

        return self::item(
            "$a $word, чем $b. $b $word, чем $c. Кто из них $asked?",
            $options,
            self::indexOf($right, $options),
            "По убыванию: $a, $b, $c. Значит, $asked — $right.",
        );
    }

    /** @return Item */
    private static function weekday(Rng $rng): array
    {
        $start = $rng->range(0, 7);
        $shift = $rng->int(8, 12);
        $right = self::DAYS[($start + $shift) % 7];
        $options = self::dayOptions($rng, $right);
        $rest = $shift - 7;

        return self::item(
            "Сегодня " . self::DAYS[$start] . ". Какой день недели будет через $shift дней?",
            array_map(self::capitalize(...), $options),
            self::indexOf($right, $options),
            "$shift дней — это неделя и ещё $rest. Отсчитываем $rest от «" . self::DAYS[$start] . "» — получаем «{$right}».",
        );
    }

    /** @return Item */
    private static function order4(Rng $rng): array
    {
        // Истинный порядок: d, a, b, c (от самого быстрого).
        [$a, $b, $c, $d] = $rng->sample(self::NAMES, 4);
        $clues = ["$a бегает быстрее, чем $b.", "$c бегает медленнее, чем $b.", "$d бегает быстрее, чем $a."];
        $clues = $rng->shuffle($clues);
        $askFast = $rng->float() < 0.5;
        $options = $rng->shuffle([$a, $b, $c, $d]);
        $right = $askFast ? $d : $c;

        return self::item(
            implode(' ', $clues) . ' Кто бегает ' . ($askFast ? 'быстрее' : 'медленнее') . ' всех?',
            [...$options, 'Нельзя определить'],
            self::indexOf($right, $options),
            "От самого быстрого к самому медленному: $d, $a, $b, $c.",
        );
    }

    /** @return Item */
    private static function pen(Rng $rng): array
    {
        $pen = $rng->choice([5, 10, 15, 20]);
        $diff = $rng->choice([100, 200]);
        $total = $diff + 2 * $pen;
        $notebook = $pen + $diff;
        $cheaperPen = $total - $diff;
        [$options, $right] = self::numericOptions($rng, $pen, [$cheaperPen, $pen * 2 + 5, intdiv($diff, 10), $pen + 5, $pen * 3]);

        return self::item(
            "Тетрадь и ручка вместе стоят $total ₽. Тетрадь дороже ручки на $diff ₽. Сколько рублей стоит ручка?",
            $options,
            $right,
            "Ручка — $pen ₽, тетрадь — $notebook ₽, вместе $total ₽. "
                . "При ручке за $cheaperPen ₽ тетрадь стоила бы $total ₽, и сумма вышла бы больше.",
        );
    }

    /** @return Item */
    private static function dayShift(Rng $rng): array
    {
        $before = $rng->range(0, 7); // позавчера
        $right = self::DAYS[($before + 4) % 7];
        $options = self::dayOptions($rng, $right);

        return self::item(
            'Позавчерашний день — ' . self::DAYS[$before] . '. Какой день недели будет послезавтра?',
            array_map(self::capitalize(...), $options),
            self::indexOf($right, $options),
            'От позавчера до послезавтра — четыре дня. Отсчитываем четыре дня и попадаем на '
                . self::DAYS_ACC[($before + 4) % 7] . '.',
        );
    }

    /** @return Item */
    private static function machines(Rng $rng): array
    {
        $n = $rng->choice([5, 6, 7, 8]);
        $m = $rng->choice([40, 60, 100]);
        [$options, $right] = self::numericOptions($rng, $n, [$m, 1, intdiv($m, $n), $n * 2, intdiv($m * $n, 10)]);

        return self::item(
            "$n станков за $n минут делают $n деталей. За сколько минут $m станков сделают $m деталей?",
            $options,
            $right,
            "Один станок делает одну деталь за $n минут. $m станков за те же $n минут сделают $m деталей.",
        );
    }

    /** @return Item */
    private static function syllogism(Rng $rng): array
    {
        [$prompt, $options, $right, $explain] = $rng->choice([
            [
                'Все розы — цветы. Некоторые цветы быстро вянут. Что из этого следует наверняка?',
                ['Все розы быстро вянут', 'Некоторые розы быстро вянут', 'Ни одна роза не вянет быстро',
                    'Ничего из перечисленного'],
                'Ничего из перечисленного',
                'Быстро вянущие цветы могут оказаться не розами, поэтому о розах ничего утверждать нельзя.',
            ],
            [
                'Некоторые студенты — спортсмены. Все спортсмены встают рано. Что из этого следует наверняка?',
                ['Все студенты встают рано', 'Некоторые студенты встают рано', 'Ни один студент не встаёт рано',
                    'Ничего из перечисленного'],
                'Некоторые студенты встают рано',
                'Те студенты, которые спортсмены, встают рано. Про остальных студентов ничего не известно.',
            ],
            [
                'Все жители острова умеют плавать. Марк не умеет плавать. Что из этого следует наверняка?',
                ['Марк живёт на острове', 'Марк не живёт на острове', 'Марк скоро научится плавать',
                    'Ничего из перечисленного'],
                'Марк не живёт на острове',
                'Если бы Марк жил на острове, он умел бы плавать. Раз не умеет — он не житель острова.',
            ],
        ]);

        return self::item($prompt, $options, self::indexOf($right, $options), $explain);
    }

    /** @return Item */
    private static function socks(Rng $rng): array
    {
        [$k, $word] = $rng->choice([[3, 'трёх'], [4, 'четырёх'], [5, 'пяти']]);
        $next = $k + 1;
        [$options, $right] = self::numericOptions($rng, $next, [$k, 2, $k * 2, $k + 2, $k - 1]);

        return self::item(
            "В тёмном ящике вперемешку лежат носки $word цветов. Какое наименьшее число носков нужно достать, "
                . 'не глядя, чтобы среди них наверняка оказались два одного цвета?',
            $options,
            $right,
            "В худшем случае первые $k носков окажутся разных цветов. "
                . "Следующий, {$next}-й, обязательно совпадёт с одним из них.",
        );
    }

    /** @return Item */
    private static function age(Rng $rng): array
    {
        [$times, $word] = $rng->choice([[2, 'вдвое'], [3, 'втрое']]);
        $son = $times === 2 ? $rng->int(14, 20) : $rng->int(6, 12);
        $years = $rng->int(4, 9);
        $father = $times * ($son + $years) - $years;
        $fatherThen = $father + $years;
        $sonThen = $son + $years;
        [$options, $right] = self::numericOptions($rng, $years, [$years + 2, $years * 2, $years - 1, $years + 5, $son]);

        return self::item(
            "Отцу $father лет, сыну — $son. Через сколько лет отец будет $word старше сына?",
            $options,
            $right,
            "Через $years лет отцу будет $fatherThen, сыну — $sonThen, а $sonThen × $times = $fatherThen.",
        );
    }

    /** @return Item */
    private static function lilies(Rng $rng): array
    {
        $days = $rng->choice([20, 30, 48]);
        $dayBeforeFull = $days - 1;
        [$options, $right] = self::numericOptions(
            $rng,
            $dayBeforeFull,
            [intdiv($days, 2), $days - 2, intdiv($days, 4), $days - 10, intdiv($days, 2) + 1],
        );

        return self::item(
            "Площадь, покрытая кувшинками, каждый день удваивается. Всё озеро заросло за $days дней. "
                . 'За сколько дней заросла половина озера?',
            $options,
            $right,
            "За день площадь удваивается, значит накануне полного зарастания — на {$dayBeforeFull}-й день — была покрыта ровно половина.",
        );
    }

    /** @return Item */
    private static function tournament(Rng $rng): array
    {
        $n = $rng->choice([5, 6, 7, 8]);
        $pairs = $n * ($n - 1);
        $games = intdiv($pairs, 2);
        [$options, $right] = self::numericOptions($rng, $games, [$pairs, $n * $n, $n * 2, $games + $n, $games - 1]);

        return self::item(
            "В турнире $n участников, каждый сыграл с каждым ровно одну партию. Сколько всего партий сыграно?",
            $options,
            $right,
            "Каждый из $n участников играет с " . ($n - 1) . " соперниками: $n × " . ($n - 1) . " = $pairs. "
                . "Но каждая партия посчитана дважды, поэтому делим пополам: $games.",
        );
    }

    /** @return Item */
    private static function liar(Rng $rng): array
    {
        [$a, $b, $c] = $rng->sample(self::NAMES, 3);
        $options = [$a, $b, $c, 'Нельзя определить'];

        return self::item(
            "Вазу разбил кто-то один из троих. $a говорит: «Виновник — {$b}». $b говорит: «Это не я». "
                . "$c говорит: «Это не я». Известно, что правду сказал только один из них. Кто разбил вазу?",
            $options,
            2,
            "Если виновник — $a или $b, правдивыми оказываются два утверждения. Только если виновник — $c, "
                . "правду говорит один человек: $b.",
        );
    }

    /** @return Item */
    private static function coins(Rng $rng): array
    {
        [$coins, $weighings] = $rng->choice([[9, 2], [27, 3]]);
        [$options, $right] = self::numericOptions($rng, $weighings, [1, 2, 3, 4, 5, intdiv($coins, 2)]);

        return self::item(
            "Среди $coins одинаковых на вид монет одна фальшивая — она легче остальных. За какое наименьшее число "
                . 'взвешиваний на чашечных весах без гирь её можно найти наверняка?',
            $options,
            $right,
            'Каждым взвешиванием монеты делят на три равные кучки: если чаши в равновесии, фальшивая в отложенной, '
                . "иначе — в более лёгкой. Так число подозрительных монет сокращается втрое, и хватает $weighings взвешиваний.",
        );
    }

    /** @return Item */
    private static function snail(Rng $rng): array
    {
        [$height, $up, $down, $day] = $rng->choice([[10, 3, 2, 8], [12, 4, 2, 5], [9, 4, 3, 6]]);
        $gain = $up - $down;
        $startOfDay = ($day - 1) * $gain; // высота к утру последнего дня
        [$options, $right] = self::numericOptions(
            $rng,
            $day,
            [intdiv($height, $gain), $day + 1, $day - 1, intdiv($height, $up), $day + 2],
        );

        return self::item(
            "Улитка ползёт по столбу высотой $height м. За день она поднимается на $up м, а за ночь сползает на $down м. "
                . 'На какой по счёту день она доберётся до вершины?',
            $options,
            $right,
            "За сутки улитка продвигается на $gain м, но в последний день ей достаточно дневного подъёма. "
                . "К утру {$day}-го дня она на высоте $startOfDay м и за день проходит оставшиеся "
                . ($height - $startOfDay) . ' м.',
        );
    }
}
