<?php

declare(strict_types=1);

namespace Iq\Test;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Генератор случайных чисел для сборки теста. С одинаковым seed выдаёт одинаковую
 * последовательность — так тесты знают верные ответы. Методы повторяют random.Random из Python
 * по смыслу (не по значениям: последовательности у PHP и Python разные).
 */
final class Rng
{
    private Randomizer $r;

    public function __construct(int $seed)
    {
        // Не Mt19937: он берёт лишь младшие 32 бита seed, и по заданиям, видным в браузере, seed (а с ним
        // и верные ответы) находился бы перебором 2^32 вариантов. Xoshiro256** получает все 64 бита через SHA-256.
        $this->r = new Randomizer(new Xoshiro256StarStar(hash('sha256', pack('J', $seed), true)));
    }

    /** Новый seed для боевого теста — криптостойкий. */
    public static function freshSeed(): int
    {
        return random_int(0, PHP_INT_MAX);
    }

    /** Целое в [$min, $max] включительно (как randint). */
    public function int(int $min, int $max): int
    {
        return $this->r->getInt($min, $max);
    }

    /** Целое в [$start, $stop) с шагом (как randrange). */
    public function range(int $start, int $stop, int $step = 1): int
    {
        $count = intdiv($stop - $start + $step - 1, $step);
        return $start + $step * $this->r->getInt(0, $count - 1);
    }

    /** Число в [0, 1) (как random). */
    public function float(): float
    {
        return $this->r->nextFloat();
    }

    /** Число в [$min, $max] (как uniform). */
    public function uniform(float $min, float $max): float
    {
        return $min + ($max - $min) * $this->r->nextFloat();
    }

    /**
     * Случайный элемент (как choice).
     *
     * @template T
     * @param non-empty-list<T> $items
     * @return T
     */
    public function choice(array $items): mixed
    {
        return $items[$this->r->getInt(0, count($items) - 1)];
    }

    /**
     * $k разных элементов в случайном порядке (как sample).
     *
     * @template T
     * @param list<T> $items
     * @return list<T>
     */
    public function sample(array $items, int $k): array
    {
        if ($k > count($items)) {
            throw new \InvalidArgumentException("sample: $k > " . count($items));
        }
        return array_slice($this->shuffle($items), 0, $k);
    }

    /**
     * Перемешанная копия (в отличие от Python — не на месте).
     *
     * @template T
     * @param list<T> $items
     * @return list<T>
     */
    public function shuffle(array $items): array
    {
        return array_values($this->r->shuffleArray($items));
    }
}
