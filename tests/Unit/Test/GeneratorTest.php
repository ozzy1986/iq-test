<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Test;

use Iq\Test\Bank;
use Iq\Test\Categories;
use Iq\Test\Generator;
use Iq\Test\Matrix;
use Iq\Test\NumericSeries;
use PHPUnit\Framework\TestCase;

final class GeneratorTest extends TestCase
{
    private const int SEEDS = 300;
    private const array LOGIC_KINDS = [
        'order3', 'weekday', 'order4', 'pen', 'day_shift', 'machines', 'syllogism', 'socks',
        'age', 'lilies', 'tournament', 'liar', 'coins', 'snail',
    ];

    /** @var array<string, list<string>>|null */
    private static ?array $fixtureKeys = null;

    /**
     * Наборы ключей по типу задания из теста, собранного Python-версией.
     *
     * @return list<string>
     */
    private static function fixtureKeys(string $type): array
    {
        if (self::$fixtureKeys === null) {
            /** @var array{tests: list<list<array<string, mixed>>>} $data */
            $data = json_decode((string) file_get_contents(__DIR__ . '/../../fixtures/questions.json'), true, 512, JSON_THROW_ON_ERROR);
            self::$fixtureKeys = [];
            foreach ($data['tests'] as $test) {
                foreach ($test as $q) {
                    $keys = array_keys($q);
                    sort($keys);
                    self::assertIsString($q['kind']);
                    self::$fixtureKeys[explode(':', $q['kind'])[0]] = $keys;
                }
            }
        }
        return self::$fixtureKeys[$type];
    }

    /** @param array{text: string}|array{fig: array<string, mixed>} $option */
    private static function optText(array $option): string
    {
        return $option['text'] ?? self::fail('нет text');
    }

    /**
     * @param array{text: string}|array{fig: array{shape: string, count: int, fill: string, rot: int, size: int|float}} $option
     * @return array{shape: string, count: int, fill: string, rot: int, size: int|float}
     */
    private static function optFig(array $option): array
    {
        return $option['fig'] ?? self::fail('нет fig');
    }

    public function testShapeAndBlueprint(): void
    {
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            $qs = Generator::build($seed);
            self::assertCount(Categories::TOTAL, $qs);
            $perCat = [];
            $diffs = [];
            $prev = 0;
            foreach ($qs as $i => $q) {
                self::assertSame('q' . ($i + 1), $q['id']);
                self::assertGreaterThanOrEqual($prev, $q['difficulty']);
                $prev = $q['difficulty'];
                $perCat[$q['cat']][] = $q['difficulty'];
                $diffs[] = $q['difficulty'];
                self::assertMatchesRegularExpression('/^(pattern|num|logic|verbal):[1-5]:[a-z0-9_]+$/', $q['kind']);
                self::assertStringStartsWith("{$q['cat']}:{$q['difficulty']}:", $q['kind']);
                $keys = array_keys($q);
                sort($keys);
                self::assertSame(self::fixtureKeys($q['cat']), $keys, "seed $seed {$q['id']}");
                self::assertArrayNotHasKey('_order', $q);
                self::assertGreaterThanOrEqual(0, $q['correct']);
                self::assertLessThan(count($q['options']), $q['correct']);
            }
            foreach (Categories::BLUEPRINT as $cat => $ds) {
                $got = $perCat[$cat];
                sort($got);
                self::assertSame($ds, $got, "seed $seed $cat");
            }
        }
    }

    public function testKindNames(): void
    {
        $seen = [];
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            foreach (Generator::build($seed) as $q) {
                [$cat, $d, $name] = explode(':', $q['kind']);
                $seen[$cat][$name] = true;
                match ($cat) {
                    'num' => self::assertContains($name, NumericSeries::KINDS[(int) $d]),
                    'logic' => self::assertContains($name, self::LOGIC_KINDS),
                    'verbal' => self::assertSame((int) $d, Bank::VERBAL[(int) substr($name, 1)][0]),
                    default => self::assertContains($name, ['matrix', 'arrows']),
                };
            }
        }
        self::assertSame(['matrix', 'arrows'], array_keys($seen['pattern']));
        self::assertCount(15, $seen['num']);
    }

    public function testOptionsAreUnique(): void
    {
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            foreach (Generator::build($seed) as $q) {
                $opts = $q['options'];
                foreach ($opts as $i => $a) {
                    foreach ($opts as $j => $b) {
                        if ($i < $j) {
                            self::assertNotEquals($a, $b, "seed $seed {$q['id']}");
                        }
                    }
                }
            }
        }
    }

    public function testNumericAnswerFollowsRule(): void
    {
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            foreach (Generator::build($seed) as $q) {
                if ($q['cat'] !== 'num') {
                    continue;
                }
                $name = explode(':', $q['kind'])[2];
                self::assertArrayHasKey('series', $q);
                self::assertStringEndsWith(', ?', $q['series']);
                $s = array_map(intval(...), explode(', ', substr($q['series'], 0, -3)));
                $expected = self::nextTerm($name, $s);
                self::assertCount(5, $q['options']);
                foreach ($q['options'] as $o) {
                    self::assertArrayHasKey('text', $o);
                    self::assertMatchesRegularExpression('/^[1-9][0-9]*$/', $o['text']);
                }
                self::assertSame((string) $expected, self::optText($q['options'][$q['correct']]), "seed $seed $name {$q['series']}");
                self::assertStringContainsString("Ответ: $expected.", $q['explain']);
            }
        }
    }

    /** @param list<int> $s */
    private static function nextTerm(string $name, array $s): int
    {
        $n = count($s);
        $l = $s[$n - 1];
        $p = $s[$n - 2];
        return match ($name) {
            'arith' => $l + ($l - $p),
            'geom' => $l * intdiv($s[1], $s[0]),
            'alt' => $l - ($s[1] - $s[2]),
            'grow' => $l + ($l - $p) + 1,
            'sq' => (int) (sqrt($l) + 1) ** 2,
            'dbl' => $l + 2 * ($l - $p),
            'fib' => $l + $p,
            'mix' => $s[6] + ($s[2] - $s[0]),
            'rec' => 2 * $l + ($s[1] - 2 * $s[0]),
            'second' => $l + ($l - $p) + (($s[2] - $s[1]) - ($s[1] - $s[0])),
            'triple' => 3 * $l - (3 * $s[0] - $s[1]),
            'ops' => $l + ($s[2] - $s[1]),
            'fact' => $l * ($n + 1),
            'trib' => $l + $p + $s[$n - 3],
            'sqd' => $l + $n ** 2,
            default => self::fail("неизвестный тип $name"),
        };
    }

    public function testMatricesAreConsistent(): void
    {
        $ruleChecks = [
            'одинаково во всей строке' => 'row',
            'одинаково во всём столбце' => 'col',
            'по одному разу' => 'latin',
            'столько фигур' => 'sum',
        ];
        $matrices = 0;
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            foreach (Generator::build($seed) as $q) {
                if ($q['kind'] === "pattern:{$q['difficulty']}:arrows" || $q['cat'] !== 'pattern') {
                    continue;
                }
                $matrices++;
                self::assertArrayHasKey('figure', $q);
                self::assertSame(3, $q['figure']['cols']);
                self::assertCount(9, $q['figure']['cells']);
                self::assertNull($q['figure']['cells'][8]);
                self::assertCount(6, $q['options']);
                $answer = self::optFig($q['options'][$q['correct']]);
                $cells = $q['figure']['cells'];
                $cells[8] = $answer;
                foreach ($q['options'] as $i => $o) {
                    self::assertSame(['shape', 'count', 'fill', 'rot', 'size'], array_keys(self::optFig($o)));
                    if ($i !== $q['correct']) {
                        self::assertNotEquals($answer, self::optFig($o));
                    }
                }
                // Признаки из пояснения: каждый подчиняется названному правилу, остальные — постоянны.
                $named = [];
                foreach (explode('; ', substr($q['explain'], strlen('Правила: '), -1)) as $part) {
                    [$title, $text] = explode(' — ', $part);
                    $attr = array_search($title, Matrix::ATTR_NAME, true);
                    self::assertIsString($attr);
                    $kind = null;
                    foreach ($ruleChecks as $needle => $k) {
                        if (str_contains($text, $needle)) {
                            $kind = $k;
                        }
                    }
                    $named[$attr] = $kind;
                }
                foreach (['shape', 'fill', 'count', 'size'] as $attr) {
                    $g = [];
                    foreach ($cells as $i => $c) {
                        self::assertIsArray($c);
                        $g[intdiv($i, 3)][$i % 3] = $c[$attr];
                    }
                    if (!isset($named[$attr])) {
                        self::assertCount(1, array_unique(array_merge(...$g), SORT_REGULAR), "seed $seed const $attr");
                        continue;
                    }
                    self::assertTrue(self::gridFits($g, $named[$attr]), "seed $seed {$q['explain']} $attr");
                }
            }
        }
        self::assertGreaterThan(1000, $matrices);
    }

    /**
     * @param array<int, array<int, int|float|string>> $g
     */
    private static function gridFits(array $g, ?string $rule): bool
    {
        $distinct = static fn (array $v): bool => count(array_unique($v, SORT_REGULAR)) === count($v);
        $col = static fn (int $c): array => [$g[0][$c], $g[1][$c], $g[2][$c]];
        switch ($rule) {
            case 'row':
                return $g[0][0] == $g[0][1] && $g[0][1] == $g[0][2] && $g[1][0] == $g[1][1] && $g[1][1] == $g[1][2]
                    && $g[2][0] == $g[2][1] && $g[2][1] == $g[2][2] && $distinct([$g[0][0], $g[1][0], $g[2][0]]);
            case 'col':
                return $g[0][0] == $g[1][0] && $g[1][0] == $g[2][0] && $g[0][1] == $g[1][1] && $g[1][1] == $g[2][1]
                    && $g[0][2] == $g[1][2] && $g[1][2] == $g[2][2] && $distinct($g[0]);
            case 'latin':
                return $distinct($g[0]) && $distinct($g[1]) && $distinct($g[2])
                    && $distinct($col(0)) && $distinct($col(1)) && $distinct($col(2));
            case 'sum':
                foreach ($g as $row) {
                    if (!is_int($row[0]) || !is_int($row[1]) || $row[0] + $row[1] !== $row[2]) {
                        return false;
                    }
                }
                return true;
            default:
                return false;
        }
    }

    public function testArrowsFollowStepRule(): void
    {
        $arrows = 0;
        for ($seed = 1; $seed <= self::SEEDS; $seed++) {
            foreach (Generator::build($seed) as $q) {
                if (!str_ends_with($q['kind'], ':arrows')) {
                    continue;
                }
                $arrows++;
                self::assertArrayHasKey('figure', $q);
                self::assertSame(5, $q['figure']['cols']);
                self::assertCount(5, $q['figure']['cells']);
                self::assertNull($q['figure']['cells'][4]);
                self::assertCount(6, $q['options']);
                $a = [];
                for ($i = 0; $i < 4; $i++) {
                    $c = $q['figure']['cells'][$i] ?? self::fail('нет клетки');
                    self::assertSame('arrow', $c['shape']);
                    $a[] = $c['rot'];
                }
                $s = [($a[1] - $a[0] + 360) % 360, ($a[2] - $a[1] + 360) % 360, ($a[3] - $a[2] + 360) % 360];
                $answer = self::optFig($q['options'][$q['correct']]);
                if ($q['difficulty'] <= 2) {
                    self::assertSame([$s[0], $s[0]], [$s[1], $s[2]]);
                    self::assertContains($s[0], [45, 90, 135]);
                    $next = $s[0];
                } else {
                    self::assertSame([$s[0] + 45, $s[1] + 45], [$s[1], $s[2]]);
                    self::assertContains($s[0], [45, 90]);
                    $next = $s[2] + 45;
                }
                self::assertSame(($a[3] + $next) % 360, $answer['rot']);
                foreach ($q['options'] as $o) {
                    self::assertSame('arrow', self::optFig($o)['shape']);
                    self::assertSame(0, self::optFig($o)['rot'] % 45);
                }
            }
        }
        self::assertSame(self::SEEDS * 2, $arrows);
    }

    public function testSizeOneStaysIntegerInJson(): void
    {
        for ($seed = 1; $seed <= 50; $seed++) {
            $json = json_encode(Generator::build($seed), JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString('"size":1.0', $json);
            self::assertStringNotContainsString('"rot":0.0', $json);
        }
    }

    public function testPublicQuestionsLeakNothing(): void
    {
        for ($seed = 1; $seed <= 50; $seed++) {
            $qs = Generator::build($seed);
            $pub = Generator::publicQuestions($qs);
            self::assertCount(30, $pub);
            foreach ($pub as $i => $p) {
                self::assertSame($qs[$i]['id'], $p['id']);
                self::assertSame(Categories::TITLES[$qs[$i]['cat']], $p['category']);
                self::assertSame($qs[$i]['options'], $p['options']);
                self::assertSame($qs[$i]['prompt'], $p['prompt']);
                foreach (['correct', 'explain', 'kind', 'cat', 'difficulty'] as $secret) {
                    self::assertArrayNotHasKey($secret, $p);
                }
                self::assertSame(isset($qs[$i]['series']), isset($p['series']));
                self::assertSame(isset($qs[$i]['figure']), isset($p['figure']));
                self::assertSame([], array_diff(array_keys($p), ['id', 'prompt', 'series', 'figure', 'options', 'category']));
            }
        }
    }

    public function testDeterminism(): void
    {
        self::assertSame(Generator::build(12345), Generator::build(12345));
        $seen = [];
        for ($seed = 1; $seed <= 100; $seed++) {
            $seen[json_encode(Generator::build($seed), JSON_THROW_ON_ERROR)] = true;
        }
        self::assertCount(100, $seen);
    }

    public function testBuildIsFast(): void
    {
        Generator::build(0);
        $start = hrtime(true);
        for ($seed = 1; $seed <= 50; $seed++) {
            Generator::build($seed);
        }
        $ms = (hrtime(true) - $start) / 1e6 / 50;
        self::assertLessThan(20.0, $ms);
    }
}
