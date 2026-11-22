<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Test;

use Iq\Test\Rng;
use PHPUnit\Framework\TestCase;

final class RngTest extends TestCase
{
    public function testSameSeedSameSequence(): void
    {
        $a = new Rng(42);
        $b = new Rng(42);
        for ($i = 0; $i < 50; $i++) {
            self::assertSame($a->int(1, 1000), $b->int(1, 1000));
        }
        self::assertSame((new Rng(7))->shuffle(range(1, 20)), (new Rng(7))->shuffle(range(1, 20)));
    }

    /**
     * Mt19937 берёт только младшие 32 бита seed: всех тестов было бы 2^32, и по 30 заданиям, которые видит
     * браузер, перебором восстанавливался бы seed — а с ним все верные ответы. Старшие биты должны значить.
     */
    public function testSeedsDifferingAbove32BitsGiveDifferentSequences(): void
    {
        foreach ([1, 12345, 0x7fffffff] as $low) {
            $a = new Rng($low);
            $b = new Rng($low + (1 << 32));
            $c = new Rng($low | (1 << 62));
            $seqA = array_map(static fn (): int => $a->int(0, PHP_INT_MAX), range(1, 8));
            $seqB = array_map(static fn (): int => $b->int(0, PHP_INT_MAX), range(1, 8));
            $seqC = array_map(static fn (): int => $c->int(0, PHP_INT_MAX), range(1, 8));
            self::assertNotSame($seqA, $seqB);
            self::assertNotSame($seqA, $seqC);
        }
    }

    public function testRangesAreRespected(): void
    {
        $r = new Rng(1);
        for ($i = 0; $i < 500; $i++) {
            $v = $r->range(0, 360, 45);
            self::assertContains($v, [0, 45, 90, 135, 180, 225, 270, 315]);
            self::assertGreaterThanOrEqual(2, $r->int(2, 4));
            self::assertLessThanOrEqual(4, $r->int(2, 4));
            $f = $r->float();
            self::assertTrue($f >= 0 && $f < 1);
        }
    }

    public function testSampleGivesDistinctItems(): void
    {
        $s = (new Rng(3))->sample(['a', 'b', 'c', 'd', 'e'], 3);
        self::assertCount(3, $s);
        self::assertSame($s, array_values(array_unique($s)));
    }
}
