<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Test;

use Iq\Test\Generator;
use PHPUnit\Framework\TestCase;

/**
 * Generator::build(seed) обязан давать ровно те же задания, что до рефакторинга (tests/fixtures/generator_golden.json,
 * снят tools/golden-generator.php со старого кода): по seed из токена первого задания тест пересобирается сутки спустя.
 */
final class GeneratorGoldenTest extends TestCase
{
    public function testEverySeedBuildsTheSameTestAsBefore(): void
    {
        $golden = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/generator_golden.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($golden);
        self::assertCount(50, $golden);
        foreach ($golden as $seed => $hash) {
            $json = json_encode(Generator::build((int) $seed), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            self::assertSame($hash, hash('sha256', $json), "seed $seed");
        }
    }
}
