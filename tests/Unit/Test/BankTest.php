<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Test;

use Iq\Test\Bank;
use Iq\Test\Rng;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Проверяем банк на поведение, а не на конкретные значения случайных чисел: ответ в каждом
 * задании должен быть верным по условию, варианты — разными, все шаблоны — достижимыми.
 */
final class BankTest extends TestCase
{
    /** Сколько seed прогоняем на каждую сложность. */
    private const int SEEDS = 200;

    /** Шаблоны логики по сложности. Имя (kind) — имя шаблона без ведущего подчёркивания. */
    private const array LOGIC_KINDS = [
        1 => ['order3', 'weekday'],
        2 => ['order4', 'pen', 'day_shift'],
        3 => ['machines', 'syllogism', 'socks'],
        4 => ['age', 'lilies', 'tournament'],
        5 => ['liar', 'coins', 'snail'],
    ];

    /** Календарь — независимый эталон, а не копия из банка. */
    private const array WEEK = ['понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота', 'воскресенье'];

    /** @return iterable<string, array{int}> */
    public static function difficulties(): iterable
    {
        foreach ([1, 2, 3, 4, 5] as $difficulty) {
            yield "сложность $difficulty" => [$difficulty];
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function logicKinds(): iterable
    {
        foreach (self::LOGIC_KINDS as $difficulty => $kinds) {
            foreach ($kinds as $kind) {
                yield "$kind (сложность $difficulty)" => [$kind, $difficulty];
            }
        }
    }

    public function testVerbalItemsAreWellFormed(): void
    {
        foreach ([1, 2, 3, 4, 5] as $difficulty) {
            for ($seed = 0; $seed < self::SEEDS; $seed++) {
                $q = Bank::verbal(new Rng($seed), $difficulty);
                self::assertMatchesRegularExpression('/^v\d+$/', $q['kind']);
                $index = (int) substr($q['kind'], 1);
                $bank = Bank::VERBAL;
                self::assertArrayHasKey($index, $bank);
                [$level, $prompt, $answers, $right, $explain] = $bank[$index];
                self::assertSame($difficulty, $level, "{$q['kind']} не той сложности");
                $this->assertWellFormed($q);
                self::assertSame($prompt, $q['prompt']);
                self::assertEqualsCanonicalizing($answers, $q['options']);
                self::assertSame($right, $q['options'][$q['correct']]);
                self::assertSame($explain, $q['explain']);
            }
        }
    }

    #[DataProvider('difficulties')]
    public function testEveryVerbalItemIsReachable(int $difficulty): void
    {
        $expected = [];
        foreach (Bank::VERBAL as $index => [$level]) {
            if ($level === $difficulty) {
                $expected[] = "v$index";
            }
        }
        self::assertNotEmpty($expected);

        $seen = [];
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $seen[Bank::verbal(new Rng($seed), $difficulty)['kind']] = true;
        }
        foreach ($expected as $kind) {
            self::assertArrayHasKey($kind, $seen, "$kind не выпадает ни на одном seed");
        }
    }

    #[DataProvider('difficulties')]
    public function testLogicItemsAreWellFormed(int $difficulty): void
    {
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $q = Bank::logic(new Rng($seed), $difficulty);
            self::assertContains($q['kind'], self::LOGIC_KINDS[$difficulty]);
            $this->assertWellFormed($q);
        }
    }

    #[DataProvider('difficulties')]
    public function testEveryLogicTemplateIsReachable(int $difficulty): void
    {
        $seen = [];
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $seen[Bank::logic(new Rng($seed), $difficulty)['kind']] = true;
        }
        foreach (self::LOGIC_KINDS[$difficulty] as $kind) {
            self::assertArrayHasKey($kind, $seen, "шаблон $kind не выпадает ни на одном seed");
        }
    }

    #[DataProvider('logicKinds')]
    public function testLogicAnswerIsCorrect(string $kind, int $difficulty): void
    {
        $hits = 0;
        for ($seed = 0; $seed < self::SEEDS; $seed++) {
            $q = Bank::logic(new Rng($seed), $difficulty);
            if ($q['kind'] !== $kind) {
                continue;
            }
            $hits++;
            $this->assertCorrectAnswer($kind, $q);
        }
        self::assertGreaterThan(0, $hits, "$kind не выпал ни разу");
    }

    #[DataProvider('difficulties')]
    public function testSameSeedGivesSameItem(int $difficulty): void
    {
        for ($seed = 0; $seed < 20; $seed++) {
            self::assertSame(Bank::verbal(new Rng($seed), $difficulty), Bank::verbal(new Rng($seed), $difficulty));
            self::assertSame(Bank::logic(new Rng($seed), $difficulty), Bank::logic(new Rng($seed), $difficulty));
        }
    }

    public function testUnknownVerbalDifficultyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Bank::verbal(new Rng(1), 6);
    }

    public function testUnknownLogicDifficultyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Bank::logic(new Rng(1), 0);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertWellFormed(array $q): void
    {
        self::assertNotSame('', $q['prompt']);
        self::assertNotSame('', $q['explain']);
        self::assertGreaterThanOrEqual(2, count($q['options']));
        self::assertGreaterThanOrEqual(0, $q['correct']);
        self::assertLessThan(count($q['options']), $q['correct']);
        self::assertCount(count(array_unique($q['options'])), $q['options'], 'варианты повторяются');
        foreach ([$q['prompt'], $q['explain'], ...$q['options']] as $text) {
            self::assertDoesNotMatchRegularExpression('/[{}]/u', $text, 'не подставлен плейсхолдер');
        }
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertCorrectAnswer(string $kind, array $q): void
    {
        switch ($kind) {
            case 'weekday':
                $this->assertWeekday($q);
                break;
            case 'day_shift':
                $this->assertDayShift($q);
                break;
            case 'order3':
                $this->assertOrder3($q);
                break;
            case 'order4':
                $this->assertOrder4($q);
                break;
            case 'pen':
                $this->assertPen($q);
                break;
            case 'machines':
                $this->assertMachines($q);
                break;
            case 'syllogism':
                $this->assertSyllogism($q);
                break;
            case 'socks':
                $this->assertSocks($q);
                break;
            case 'age':
                $this->assertAge($q);
                break;
            case 'lilies':
                $this->assertLilies($q);
                break;
            case 'tournament':
                $this->assertTournament($q);
                break;
            case 'liar':
                $this->assertLiar($q);
                break;
            case 'coins':
                $this->assertCoins($q);
                break;
            case 'snail':
                $this->assertSnail($q);
                break;
            default:
                self::fail("Нет проверки для $kind");
        }
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertWeekday(array $q): void
    {
        $m = self::parse('/^Сегодня (\S+)\. Какой день недели будет через (\d+) дней\?$/u', $q['prompt']);
        $start = array_search($m[1], self::WEEK, true);
        if (! is_int($start)) {
            self::fail("Неизвестный день {$m[1]}");
        }
        $expected = self::WEEK[($start + (int) $m[2]) % 7];
        self::assertSame($expected, mb_strtolower($q['options'][$q['correct']]));
        $this->assertCapitalizedDays($q['options']);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertDayShift(array $q): void
    {
        $m = self::parse('/^Позавчерашний день — (\S+)\. Какой день недели будет послезавтра\?$/u', $q['prompt']);
        $before = array_search($m[1], self::WEEK, true);
        if (! is_int($before)) {
            self::fail("Неизвестный день {$m[1]}");
        }
        self::assertSame(self::WEEK[($before + 4) % 7], mb_strtolower($q['options'][$q['correct']]));
        $this->assertCapitalizedDays($q['options']);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertOrder3(array $q): void
    {
        $m = self::parse(
            '/^(\S+) (выше|старше), чем (\S+)\. (\S+) \2, чем (\S+)\. Кто из них ((?:выше|ниже|старше|младше) всех)\?$/u',
            $q['prompt'],
        );
        self::assertSame($m[3], $m[4], 'цепочка должна сходиться');
        // Первый в цепочке — самый высокий/старший, последний — самый низкий/младший.
        $expected = in_array($m[6], ['выше всех', 'старше всех'], true) ? $m[1] : $m[5];
        self::assertSame($expected, $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertOrder4(array $q): void
    {
        preg_match_all('/(\S+) бегает (быстрее|медленнее), чем (\S+)\./u', $q['prompt'], $clues, PREG_SET_ORDER);
        self::assertCount(3, $clues);
        $e = self::parse('/самого быстрого к самому медленному: (\S+), (\S+), (\S+), (\S+)\./u', $q['explain']);
        $order = [$e[1], $e[2], $e[3], $e[4]];

        $pos = [];
        foreach ($order as $i => $name) {
            $pos[$name] = $i;
        }
        foreach ($clues as $c) {
            // Каждое условие должно быть истинным при найденном порядке.
            if ($c[2] === 'быстрее') {
                self::assertLessThan($pos[$c[3]], $pos[$c[1]], $c[0]);
            } else {
                self::assertGreaterThan($pos[$c[3]], $pos[$c[1]], $c[0]);
            }
        }

        $ask = self::parse('/Кто бегает (быстрее|медленнее) всех\?$/u', $q['prompt']);
        $expected = $ask[1] === 'быстрее' ? $order[0] : $order[3];
        self::assertSame($expected, $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertPen(array $q): void
    {
        $m = self::parse('/вместе стоят (\d+) ₽\. Тетрадь дороже ручки на (\d+) ₽\./u', $q['prompt']);
        $pen = intdiv((int) $m[1] - (int) $m[2], 2);
        self::assertSame((string) $pen, $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertMachines(array $q): void
    {
        $m = self::parse(
            '/^(\d+) станков за (\d+) минут делают \d+ деталей\. За сколько минут \d+ станков сделают \d+ деталей\?$/u',
            $q['prompt'],
        );
        self::assertSame($m[1], $m[2]);
        self::assertSame($m[1], $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertSyllogism(array $q): void
    {
        $answer = $q['options'][$q['correct']];
        $expected = match (true) {
            str_contains($q['prompt'], 'Все розы') => 'Ничего из перечисленного',
            str_contains($q['prompt'], 'Некоторые студенты') => 'Некоторые студенты встают рано',
            str_contains($q['prompt'], 'Все жители острова') => 'Марк не живёт на острове',
            default => self::fail('Неизвестная посылка'),
        };
        self::assertSame($expected, $answer);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertSocks(array $q): void
    {
        $m = self::parse('/носки (трёх|четырёх|пяти) цветов/u', $q['prompt']);
        $k = match ($m[1]) {
            'трёх' => 3,
            'четырёх' => 4,
            'пяти' => 5,
            default => self::fail('Неизвестное число цветов'),
        };
        // Худший случай — k носков разных цветов, следующий обязательно совпадёт.
        self::assertSame((string) ($k + 1), $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertAge(array $q): void
    {
        $m = self::parse(
            '/^Отцу (\d+) лет, сыну — (\d+)\. Через сколько лет отец будет (вдвое|втрое) старше сына\?$/u',
            $q['prompt'],
        );
        $times = $m[3] === 'вдвое' ? 2 : 3;
        $father = (int) $m[1];
        $son = (int) $m[2];
        // father = times * (son + years) - years  =>  years * (times - 1) = father - times * son
        self::assertSame(0, ($father - $times * $son) % ($times - 1));
        $years = intdiv($father - $times * $son, $times - 1);
        self::assertSame((string) $years, $q['options'][$q['correct']]);
        $e = self::parse('/Через (\d+) лет/u', $q['explain']);
        self::assertSame((string) $years, $e[1]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertLilies(array $q): void
    {
        $m = self::parse('/заросло за (\d+) дней\./u', $q['prompt']);
        // Вся площадь — на дне days, половина — днём раньше.
        self::assertSame((string) ((int) $m[1] - 1), $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertTournament(array $q): void
    {
        $m = self::parse('/В турнире (\d+) участников/u', $q['prompt']);
        $n = (int) $m[1];
        self::assertSame((string) intdiv($n * ($n - 1), 2), $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertLiar(array $q): void
    {
        $m = self::parse(
            '/^Вазу разбил кто-то один из троих\. (\S+) говорит: «Виновник — (\S+)»\. (\S+) говорит: «Это не я»\. (\S+) говорит: «Это не я»\./u',
            $q['prompt'],
        );
        $a = $m[1];
        $b = $m[2];
        $c = $m[4];
        self::assertSame($b, $m[3]);
        // Перебираем виновника: ровно одно утверждение должно оказаться правдой.
        $consistent = [];
        foreach ([$a, $b, $c] as $culprit) {
            $truths = (int) ($culprit === $b) + (int) ($culprit !== $b) + (int) ($culprit !== $c);
            if ($truths === 1) {
                $consistent[] = $culprit;
            }
        }
        self::assertSame([$c], $consistent);
        self::assertSame($c, $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertCoins(array $q): void
    {
        $m = self::parse('/Среди (\d+) одинаковых/u', $q['prompt']);
        $weighings = match ((int) $m[1]) {
            9 => 2,
            27 => 3,
            default => self::fail('Неизвестное число монет'),
        };
        self::assertSame((string) $weighings, $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertSnail(array $q): void
    {
        $m = self::parse(
            '/высотой (\d+) м\. За день она поднимается на (\d+) м, а за ночь сползает на (\d+) м\./u',
            $q['prompt'],
        );
        $height = (int) $m[1];
        $up = (int) $m[2];
        $down = (int) $m[3];
        // В начале дня d улитка на (d - 1) * (up - down); день, на котором подъём доводит до вершины — ответ.
        $day = 1;
        while (($day - 1) * ($up - $down) + $up < $height) {
            $day++;
        }
        self::assertSame((string) $day, $q['options'][$q['correct']]);
    }

    /** @param list<string> $options */
    private function assertCapitalizedDays(array $options): void
    {
        foreach ($options as $option) {
            self::assertContains(mb_strtolower($option), self::WEEK);
            self::assertSame(mb_strtoupper(mb_substr($option, 0, 1)), mb_substr($option, 0, 1));
        }
    }

    /**
     * Разбирает текст шаблона регулярным выражением; если текст не совпал — тест падает.
     *
     * @return array<int|string, string>
     */
    private static function parse(string $pattern, string $subject): array
    {
        if (preg_match($pattern, $subject, $m) !== 1) {
            self::fail("Не разобрать текст: $subject");
        }
        return $m;
    }
}
