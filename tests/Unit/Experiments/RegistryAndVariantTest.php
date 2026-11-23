<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Experiments;

use Iq\Experiments\Assigner;
use Iq\Experiments\Registry;
use Iq\Infra\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RegistryAndVariantTest extends TestCase
{
    public function testDefaultRegistryHasOnlyTheSmokeExperiment(): void
    {
        self::assertSame(['smoke' => ['a' => 50, 'b' => 50]], (new Registry())->active());
    }

    public function testInactiveExperimentsAreNotAssigned(): void
    {
        $registry = new Registry([
            'smoke' => ['variants' => ['a' => 1, 'b' => 1], 'active' => true],
            'hero' => ['variants' => ['a' => 1], 'active' => false],
        ]);
        self::assertSame(['smoke'], array_keys($registry->active()));
    }

    /** @return array<string, array{array<string, array{variants: array<string, int>, active: bool}>}> */
    public static function invalid(): array
    {
        return [
            'ключ' => [['Smoke!' => ['variants' => ['a' => 1], 'active' => true]]],
            'вариант' => [['smoke' => ['variants' => ['a;b' => 1], 'active' => true]]],
            'отрицательный вес' => [['smoke' => ['variants' => ['a' => -1, 'b' => 2], 'active' => true]]],
            'нулевая сумма' => [['smoke' => ['variants' => ['a' => 0], 'active' => true]]],
        ];
    }

    /** @param array<string, array{variants: array<string, int>, active: bool}> $experiments */
    #[DataProvider('invalid')]
    public function testInvalidRegistryIsRejected(array $experiments): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Registry($experiments);
    }

    public function testVariantIsDeterministicFromTheHash(): void
    {
        $visitor = '6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b';
        // Эталон: первые 4 байта sha256("smoke:<visitor>") как беззнаковое big-endian, остаток от 100.
        $n = hexdec(substr(hash('sha256', 'smoke:' . $visitor), 0, 8));
        $expected = (int) $n % 100 < 50 ? 'a' : 'b';
        for ($i = 0; $i < 3; $i++) {
            self::assertSame($expected, Assigner::variant('smoke', $visitor, ['a' => 50, 'b' => 50]));
        }
    }

    public function testWeightsAreRespected(): void
    {
        $counts = ['a' => 0, 'b' => 0, 'c' => 0];
        for ($i = 0; $i < 4000; $i++) {
            $counts[Assigner::variant('w', Uuid::v4(), ['a' => 70, 'b' => 30, 'c' => 0])]++;
        }
        self::assertSame(0, $counts['c'], 'вариант с нулевым весом не выпадает');
        self::assertEqualsWithDelta(0.7, $counts['a'] / 4000, 0.04);
    }

    public function testExperimentsAreIndependent(): void
    {
        $same = 0;
        for ($i = 0; $i < 2000; $i++) {
            $v = Uuid::v4();
            $same += (int) (Assigner::variant('x', $v, ['a' => 1, 'b' => 1]) === Assigner::variant('y', $v, ['a' => 1, 'b' => 1]));
        }
        self::assertEqualsWithDelta(0.5, $same / 2000, 0.05);
    }
}
