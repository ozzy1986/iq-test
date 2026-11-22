<?php

declare(strict_types=1);

namespace Iq\Tests\Unit;

use Iq\Container;
use PHPUnit\Framework\TestCase;

final class ContainerTest extends TestCase
{
    public function testServiceIsBuiltOnce(): void
    {
        $c = new Container();
        $c->set(\ArrayObject::class, static fn () => new \ArrayObject());
        self::assertSame($c->get(\ArrayObject::class), $c->get(\ArrayObject::class));
    }

    /** Подмена зависимости (провайдер оплаты в тесте) должна дойти и до уже собранных сервисов, которые её держат. */
    public function testInstanceRebuildsServicesBuiltBeforeIt(): void
    {
        $c = new Container();
        $c->instance(\stdClass::class, (object) ['v' => 1]);
        $c->set(\ArrayObject::class, static fn (Container $c) => new \ArrayObject([$c->get(\stdClass::class)]));
        $before = $c->get(\ArrayObject::class);

        $replacement = (object) ['v' => 2];
        $c->instance(\stdClass::class, $replacement);

        $after = $c->get(\ArrayObject::class);
        self::assertNotSame($before, $after);
        self::assertSame($replacement, $after[0]);
    }

    public function testInstanceKeepsOtherExplicitInstances(): void
    {
        $c = new Container();
        $kept = new \ArrayObject();
        $c->instance(\ArrayObject::class, $kept);
        $c->instance(\stdClass::class, new \stdClass());
        self::assertSame($kept, $c->get(\ArrayObject::class));
    }
}
