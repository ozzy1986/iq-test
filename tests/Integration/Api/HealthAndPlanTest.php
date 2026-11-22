<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

use Iq\Infra\Database;

final class HealthAndPlanTest extends ApiTestCase
{
    public function testHealthIsOk(): void
    {
        $res = $this->send('GET', '/api/health');
        self::assertSame(200, $res->status);
        self::assertSame(['status' => 'ok'], $this->decode($res));
    }

    public function testHealthIs503WhenDatabaseIsUnreachable(): void
    {
        $this->app->instance(Database::class, new Database([
            'host' => '127.0.0.1',
            'port' => 1,
            'name' => 'iq_test_api_unreachable',
            'user' => 'nobody',
            'pass' => 'nope',
        ]));

        $this->assertError($this->send('GET', '/api/health'), 503, 'БД недоступна');
    }

    public function testPlanIsPublicWithExactTariffAndTestSize(): void
    {
        $res = $this->send('GET', '/api/plan');
        self::assertSame(200, $res->status);
        self::assertSame(
            ['plan' => self::PLAN, 'questions' => 30, 'minutes' => 15],
            $this->decode($res),
        );
    }

    public function testSessionStateCarriesTheSamePlanAsThePublicEndpoint(): void
    {
        $plan = self::arrAt($this->decode($this->send('GET', '/api/plan')), 'plan');
        $state = $this->createSession();
        self::assertSame($plan, $state['plan']);
    }
}
