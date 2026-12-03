<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Test;

use Iq\Test\Categories;
use Iq\Test\QuestionFactory;
use Iq\Test\Rng;
use PHPUnit\Framework\TestCase;

/** Одно задание любой категории и уровня — для теста, задачи дня, тренировок и дуэлей (docs/PLAN-SUBSCRIPTION.md, §5.5). */
final class QuestionFactoryTest extends TestCase
{
    public function testEveryCategoryAndLevelGivesAServerSideQuestion(): void
    {
        foreach (array_keys(Categories::TITLES) as $cat) {
            for ($d = 1; $d <= 5; $d++) {
                [$q, $type] = QuestionFactory::one(new Rng(7), $cat, $d);
                self::assertSame($cat, $q['cat']);
                self::assertSame($d, $q['difficulty']);
                self::assertStringStartsWith("$cat:$d:", $q['kind']);
                self::assertArrayNotHasKey('id', $q, 'id задания ставит тот, кто собирает набор');
                self::assertNotSame('', $type);
                self::assertArrayHasKey($q['correct'], $q['options']);
                self::assertIsString($q['explain']);
            }
        }
    }

    public function testSameSeedSameQuestion(): void
    {
        self::assertSame(QuestionFactory::one(new Rng(99), 'num', 3), QuestionFactory::one(new Rng(99), 'num', 3));
    }

    public function testArrowSlotGivesArrowSeries(): void
    {
        [$q, $type] = QuestionFactory::one(new Rng(5), 'pattern', 2, arrow: true);
        self::assertSame('arrows:2', $type);
        self::assertStringStartsWith('pattern:2:', $q['kind']);
    }

    /** Уже показанные типы не повторяются, пока есть из чего выбрать. */
    public function testAvoidedTypesAreSkipped(): void
    {
        $seen = [];
        for ($i = 0; $i < 5; $i++) {
            [, $seen[]] = QuestionFactory::one(new Rng(3), 'logic', 4, $seen);
        }
        self::assertSame($seen, array_values(array_unique($seen)));
    }

    /** Наружу — без верного ответа, пояснения, типа и сложности. */
    public function testPublicViewHidesTheAnswer(): void
    {
        foreach (array_keys(Categories::TITLES) as $cat) {
            [$q] = QuestionFactory::one(new Rng(11), $cat, 3);
            $pub = QuestionFactory::public($q + ['id' => 'q1']);
            self::assertSame('q1', $pub['id']);
            self::assertSame(Categories::title($cat), $pub['category']);
            self::assertSame($q['options'], $pub['options']);
            foreach (['correct', 'explain', 'kind', 'cat', 'difficulty'] as $secret) {
                self::assertArrayNotHasKey($secret, $pub, "$cat: $secret");
            }
        }
    }
}
