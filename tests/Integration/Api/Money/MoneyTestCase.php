<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api\Money;

use Iq\Billing\PaymentProvider;
use Iq\Http\Response;
use Iq\Infra\Time;
use Iq\Infra\Uuid;
use Iq\Tests\Integration\Api\ApiTestCase;
use Iq\Tests\Integration\Billing\Fixtures;
use Iq\Tests\Integration\Billing\ScriptedProvider;

/**
 * Оплата и отмена без эндпоинтов прохождения: прохождения кладём прямо в базу,
 * провайдер — ScriptedProvider (считает списания, исход задаёт тест).
 */
abstract class MoneyTestCase extends ApiTestCase
{
    protected ScriptedProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = new ScriptedProvider();
        $this->app->instance(PaymentProvider::class, $this->provider);
    }

    /** Завершённое прохождение в базе; дальше запросы идут от браузера его владельца. */
    protected function finishedInDb(?string $profileId = null): string
    {
        $profileId ??= Uuid::v4();
        $this->actAs($profileId);
        return Fixtures::finishedSession($this->db(), $profileId);
    }

    /** Начатое прохождение в базе; дальше запросы идут от браузера его владельца. */
    protected function startedInDb(?string $profileId = null): string
    {
        $profileId ??= Uuid::v4();
        $this->actAs($profileId);
        $id = Uuid::v4();
        $this->db()->run(
            "INSERT INTO test_sessions (id, profile_id, created_at, status, questions, answers) VALUES (?, ?, ?, 'started', '[]', '{}')",
            [$id, $profileId, Time::toDb(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))],
        );
        return $id;
    }

    protected function profileOf(string $sessionId): string
    {
        $row = $this->db()->one('SELECT profile_id FROM test_sessions WHERE id = ?', [$sessionId]);
        self::assertNotNull($row);
        return self::strAt($row, 'profile_id');
    }

    protected function storedEmail(string $sessionId): ?string
    {
        $row = $this->db()->one('SELECT email FROM test_sessions WHERE id = ?', [$sessionId]);
        self::assertNotNull($row);
        $email = $row['email'];
        self::assertTrue($email === null || is_string($email));
        return $email;
    }

    protected function subscriptionCount(string $profileId): int
    {
        return $this->countRows('SELECT COUNT(*) AS n FROM subscriptions WHERE profile_id = ?', [$profileId]);
    }

    protected function cancel(string $sessionId): Response
    {
        return $this->send('POST', "/api/sessions/$sessionId/subscription/cancel");
    }
}
