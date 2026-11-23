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
        1 => ['order3', 'weekday', 'clock', 'siblings'],
        2 => ['order4', 'pen', 'day_shift', 'queue', 'posts'],
        3 => ['machines', 'syllogism', 'socks', 'cut', 'brick'],
        4 => ['age', 'lilies', 'tournament', 'scales', 'work'],
        5 => ['liar', 'coins', 'snail', 'knights', 'bench'],
    ];

    /**
     * Первые 15 вербальных заданий: [сложность, верный ответ]. Индекс входит в kind для калибровки,
     * поэтому смысл заданий по этим индексам меняться не должен.
     */
    private const array FIRST_VERBAL = [
        [1, 'Морковь'], [1, 'Чашка'], [1, 'конуре'], [2, 'еде'], [2, 'направлению'], [2, 'Флейта'],
        [3, 'постоянный'], [3, 'пьесе'], [3, 'Луна'], [4, 'подробно'], [4, 'краткий'], [4, 'скальпелю'],
        [5, 'преступлению'], [5, 'Роман'], [5, 'мимолётный'],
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

    public function testVerbalBankIsLargeAndWellFormed(): void
    {
        $perLevel = array_fill(1, 5, 0);
        $prompts = [];
        foreach (Bank::VERBAL as $index => [$level, $prompt, $answers, $right, $explain]) {
            self::assertArrayHasKey($level, $perLevel, "v$index");
            $perLevel[$level]++;
            self::assertCount(5, $answers, "v$index: пять вариантов");
            self::assertSame($answers, array_values(array_unique($answers)), "v$index: варианты повторяются");
            self::assertCount(1, array_keys($answers, $right, true), "v$index: верный ответ ровно один раз");
            self::assertNotSame('', trim($explain), "v$index: нет пояснения");
            self::assertMatchesRegularExpression('/[?…]$/u', $prompt, "v$index");
            $key = $prompt . '|' . implode('|', $answers);
            self::assertArrayNotHasKey($key, $prompts, "v$index дублирует другое задание");
            $prompts[$key] = $index;
        }
        foreach ($perLevel as $level => $count) {
            self::assertGreaterThanOrEqual(12, $count, "вербальных заданий сложности $level меньше 12");
        }
        self::assertGreaterThanOrEqual(60, count(Bank::VERBAL));
    }

    public function testOldVerbalIndexesKeepTheirMeaning(): void
    {
        foreach (self::FIRST_VERBAL as $index => [$level, $right]) {
            self::assertSame($level, Bank::VERBAL[$index][0], "v$index");
            self::assertSame($right, Bank::VERBAL[$index][3], "v$index");
        }
    }

    /** «Северу» тоже можно было счесть верным ответом — такого варианта больше нет. */
    public function testCompassItemHasSingleAnswer(): void
    {
        [, $prompt, $answers, $right] = Bank::VERBAL[4];
        self::assertStringContainsString('компас', $prompt);
        self::assertContains($right, $answers);
        foreach (Bank::VERBAL as [, , $options]) {
            self::assertNotContains('северу', $options);
        }
        self::assertCount(5, $answers);
    }

    #[DataProvider('difficulties')]
    public function testAvoidedItemsAreNotPicked(int $difficulty): void
    {
        $all = [];
        foreach (Bank::VERBAL as $index => [$level]) {
            if ($level === $difficulty) {
                $all[] = "v$index";
            }
        }
        $avoid = array_slice($all, 0, count($all) - 1);
        $logicAvoid = array_slice(self::LOGIC_KINDS[$difficulty], 1);
        for ($seed = 0; $seed < 50; $seed++) {
            self::assertSame($all[count($all) - 1], Bank::verbal(new Rng($seed), $difficulty, $avoid)['kind']);
            self::assertSame(self::LOGIC_KINDS[$difficulty][0], Bank::logic(new Rng($seed), $difficulty, $logicAvoid)['kind']);
        }
    }

    public function testAvoidingEverythingFails(): void
    {
        $this->expectException(\LogicException::class);
        Bank::logic(new Rng(1), 1, self::LOGIC_KINDS[1]);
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
        self::assertGreaterThanOrEqual(4, count(self::LOGIC_KINDS[$difficulty]));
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
            case 'clock':
                $this->assertClock($q);
                break;
            case 'siblings':
                $this->assertSiblings($q);
                break;
            case 'queue':
                $this->assertQueue($q);
                break;
            case 'posts':
                $this->assertPosts($q);
                break;
            case 'cut':
                $this->assertCut($q);
                break;
            case 'brick':
                $this->assertBrick($q);
                break;
            case 'scales':
                $this->assertScales($q);
                break;
            case 'work':
                $this->assertWork($q);
                break;
            case 'knights':
                $this->assertKnights($q);
                break;
            case 'bench':
                $this->assertBench($q);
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
        // k взвешиваний различают не больше 3^k монет (каждое делит подозрительные на три кучки).
        $weighings = 0;
        for ($reach = 1; $reach < (int) $m[1]; $reach *= 3) {
            $weighings++;
        }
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

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertClock(array $q): void
    {
        $m = self::parse('/^\S+ начался в (\d{1,2}):(\d\d) и продолжался (\d) ч (\d{1,2}) мин\. Во сколько он закончился\?$/u', $q['prompt']);
        $end = ((int) $m[1] * 60 + (int) $m[2] + (int) $m[3] * 60 + (int) $m[4]) % (24 * 60);
        self::assertSame(sprintf('%d:%02d', intdiv($end, 60), $end % 60), $q['options'][$q['correct']]);
        foreach ($q['options'] as $option) {
            self::assertMatchesRegularExpression('/^\d{1,2}:\d\d$/', $option);
        }
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertSiblings(array $q): void
    {
        $m = self::parse('/^У \S+ (\d) брат(?:а)? и (\d) сестр(?:а|ы)\. Сколько всего детей в семье\?$/u', $q['prompt']);
        // Сама девочка тоже ребёнок в этой семье.
        self::assertSame((string) ((int) $m[1] + (int) $m[2] + 1), $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertQueue(array $q): void
    {
        $m = self::parse('/^В очереди \S+ стоит на (\d+)-м месте спереди и на (\d+)-м месте сзади\. Сколько человек в очереди\?$/u', $q['prompt']);
        self::assertSame((string) ((int) $m[1] + (int) $m[2] - 1), $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertPosts(array $q): void
    {
        $m = self::parse('/^Вдоль дорожки длиной (\d+) м поставили столбики через каждые (\d+) м, включая оба конца\. Сколько всего столбиков\?$/u', $q['prompt']);
        self::assertSame(0, (int) $m[1] % (int) $m[2]);
        self::assertSame((string) (intdiv((int) $m[1], (int) $m[2]) + 1), $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertCut(array $q): void
    {
        $m = self::parse('/^Чтобы распилить бревно на 2 части, нужно (\d+) мин\. Сколько минут нужно, чтобы распилить такое же бревно на (\d+) част(?:и|ей)\?$/u', $q['prompt']);
        self::assertSame((string) ((int) $m[1] * ((int) $m[2] - 1)), $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertBrick(array $q): void
    {
        $m = self::parse('/^Кирпич весит (\d+) кг и ещё полкирпича\. Сколько килограммов весит кирпич\?$/u', $q['prompt']);
        // x = n + x/2  =>  x = 2n
        self::assertSame((string) (2 * (int) $m[1]), $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertScales(array $q): void
    {
        $m = self::parse('/^(\d+) \S+ весят столько же, сколько (\d+) \S+\. (\d+) \S+ — столько же, сколько одна дыня\. Сколько яблок уравновесят (\d+) дын(?:и|ь)\?$/u', $q['prompt']);
        $apples = (int) $m[1];
        $pears = (int) $m[2];
        $total = (int) $m[4] * (int) $m[3] * $apples;
        self::assertSame(0, $total % $pears);
        self::assertSame((string) intdiv($total, $pears), $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertWork(array $q): void
    {
        $m = self::parse('/^\S+ красит забор за (\d+) ч, а \S+ — за (\d+) ч\. За сколько часов они покрасят забор, если будут работать вместе\?$/u', $q['prompt']);
        $a = (int) $m[1];
        $b = (int) $m[2];
        self::assertSame(0, $a * $b % ($a + $b));
        self::assertSame((string) intdiv($a * $b, $a + $b), $q['options'][$q['correct']]);
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertKnights(array $q): void
    {
        $m = self::parse('/Встретились трое: (\S+), (\S+) и (\S+)\. \1 говорит: «([^»]+)»\. \2 говорит: «([^»]+)»\. \3 говорит: «([^»]+)»\. Сколько среди них рыцарей\?$/u', $q['prompt']);
        $names = [$m[1], $m[2], $m[3]];
        $said = [$m[4], $m[5], $m[6]];
        $solutions = [];
        for ($mask = 0; $mask < 8; $mask++) {
            $knight = [];
            foreach ($names as $i => $name) {
                $knight[$name] = ($mask >> $i & 1) === 1;
            }
            $ok = true;
            foreach ($names as $i => $speaker) {
                if (self::statementHolds($said[$i], $knight) !== $knight[$speaker]) {
                    $ok = false;
                }
            }
            if ($ok) {
                $solutions[] = count(array_filter($knight));
            }
        }
        self::assertCount(1, $solutions, 'у задачи должно быть ровно одно решение: ' . $q['prompt']);
        $word = ['Ни одного', 'Один', 'Двое', 'Все трое'][$solutions[0]];
        self::assertSame($word, $q['options'][$q['correct']]);
    }

    /** @param array<string, bool> $knight */
    private static function statementHolds(string $text, array $knight): bool
    {
        $count = count(array_filter($knight));
        if (preg_match('/^(\S+) — (лжец|рыцарь)$/u', $text, $m) === 1) {
            return $knight[$m[1]] === ($m[2] === 'рыцарь');
        }
        if (preg_match('/^(\S+) и (\S+) (одного|разного) типа$/u', $text, $m) === 1) {
            return ($knight[$m[1]] === $knight[$m[2]]) === ($m[3] === 'одного');
        }
        return match ($text) {
            'Среди нас ровно один рыцарь' => $count === 1,
            'Среди нас ровно два рыцаря' => $count === 2,
            'Мы все лжецы' => $count === 0,
            'Среди нас хотя бы один лжец' => $count < 3,
            default => self::fail("Неизвестное утверждение «{$text}»"),
        };
    }

    /** @param array{kind: string, prompt: string, options: list<string>, correct: int, explain: string} $q */
    private function assertBench(array $q): void
    {
        $intro = self::parse('/^Пятеро друзей — (\S+), (\S+), (\S+), (\S+) и (\S+) — сели в ряд на скамейку\. (.+) Кто сидит на (\d)-м месте слева\?$/u', $q['prompt']);
        $names = [$intro[1], $intro[2], $intro[3], $intro[4], $intro[5]];
        $asked = (int) $intro[7] - 1;
        $clues = preg_split('/(?<=\.) /u', $intro[6]);
        self::assertIsArray($clues);
        self::assertGreaterThanOrEqual(3, count($clues), 'слишком мало условий');
        $answers = [];
        foreach (self::permutations($names) as $row) {
            $pos = array_flip($row);
            $fits = true;
            foreach ($clues as $clue) {
                $fits = $fits && self::seatClueHolds($clue, $pos);
            }
            if ($fits) {
                $answers[$row[$asked]] = true;
            }
        }
        self::assertCount(1, $answers, 'ответ должен определяться однозначно: ' . $q['prompt']);
        self::assertSame(array_key_first($answers), $q['options'][$q['correct']]);
    }

    /** @param array<string, int> $pos место каждого (0 — слева) */
    private static function seatClueHolds(string $clue, array $pos): bool
    {
        if (preg_match('/^(\S+) сидит левее, чем (\S+)\.$/u', $clue, $m) === 1) {
            return $pos[$m[1]] < $pos[$m[2]];
        }
        if (preg_match('/^(\S+) и (\S+) сидят рядом\.$/u', $clue, $m) === 1) {
            return abs($pos[$m[1]] - $pos[$m[2]]) === 1;
        }
        if (preg_match('/^(\S+) и (\S+) не сидят рядом\.$/u', $clue, $m) === 1) {
            return abs($pos[$m[1]] - $pos[$m[2]]) !== 1;
        }
        if (preg_match('/^(\S+) сидит с краю\.$/u', $clue, $m) === 1) {
            return in_array($pos[$m[1]], [0, 4], true);
        }
        if (preg_match('/^(\S+) сидит не с краю\.$/u', $clue, $m) === 1) {
            return !in_array($pos[$m[1]], [0, 4], true);
        }
        if (preg_match('/^(\S+) сидит на (\d)-м месте слева\.$/u', $clue, $m) === 1) {
            return $pos[$m[1]] === (int) $m[2] - 1;
        }
        self::fail("Неизвестное условие «{$clue}»");
    }

    /**
     * @param list<string> $items
     * @return list<list<string>>
     */
    private static function permutations(array $items): array
    {
        if (count($items) <= 1) {
            return [$items];
        }
        $out = [];
        foreach ($items as $i => $item) {
            $rest = $items;
            unset($rest[$i]);
            foreach (self::permutations(array_values($rest)) as $tail) {
                $out[] = [$item, ...$tail];
            }
        }
        return $out;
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
