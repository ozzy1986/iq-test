<?php

declare(strict_types=1);

namespace Iq\Tests\Unit\Http;

use Iq\Http\Request;
use Iq\Identity\Identity;
use PHPUnit\Framework\TestCase;

final class RequestAttributeTest extends TestCase
{
    public function testAttributeIsAddedByCopyAndSurvivesRouteParams(): void
    {
        $plain = new Request('GET', '/');
        $who = new Identity('6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b');
        $with = $plain->withAttribute($who)->withParams(['id' => 'x']);

        self::assertNull($plain->attribute(Identity::class), 'исходный запрос не изменился');
        self::assertSame($who, $with->attribute(Identity::class));
        self::assertSame('x', $with->param('id'));
    }

    public function testSameClassReplacesThePreviousValue(): void
    {
        $second = new Identity('0e1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b');
        $request = (new Request('GET', '/'))
            ->withAttribute(new Identity('6f1c2b8e-4d3a-4e5f-9a7b-1c2d3e4f5a6b'))
            ->withAttribute($second);
        self::assertSame($second, $request->attribute(Identity::class));
    }
}
