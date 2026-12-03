<?php
/**
 * Снимок «золотого» файла генератора: SHA-256 от JSON Generator::build(seed) для 50 зафиксированных seed.
 * Нужен, чтобы рефакторинг генератора (QuestionFactory) не поменял ни одного задания: по seed из токена
 * первого задания тест пересобирается, и у человека с открытой главной не должен смениться тест.
 * Запуск (только когда последовательность заданий меняется намеренно): php tools/golden-generator.php
 */
declare(strict_types=1);

use Iq\Test\Generator;

require dirname(__DIR__) . '/app/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$out = [];
foreach (golden_seeds() as $seed) {
    $out[(string) $seed] = golden_hash(Generator::build($seed));
}
file_put_contents(dirname(__DIR__) . '/tests/fixtures/generator_golden.json', json_encode($out, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
echo count($out) . " seed записано\n";

/** @return list<int> 0, мелкие, большие и крайние значения — разные ветки Rng */
function golden_seeds(): array
{
    $seeds = [0, 1, 2, 3, 42, 1000, 65535, 65536, 2 ** 31 - 1, 2 ** 31, 2 ** 32, PHP_INT_MAX, PHP_INT_MAX - 1];
    for ($i = 1; count($seeds) < 50; $i++) {
        $seeds[] = ($i * 2654435761 + 97) % PHP_INT_MAX;
    }
    return $seeds;
}

/** @param list<array<string, mixed>> $questions */
function golden_hash(array $questions): string
{
    return hash('sha256', json_encode($questions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
}
