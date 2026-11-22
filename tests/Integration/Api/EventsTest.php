<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

/** POST /api/events: принимаются только три клиентских события; ответ всегда 204. Серверные — в воронке. */
final class EventsTest extends ApiTestCase
{
    public function testTheThreeClientEventsAreStoredAndAnswer204(): void
    {
        foreach (['landing_view', 'paywall_view', 'checkout_view'] as $name) {
            $res = $this->send('POST', '/api/events', ['name' => $name]);
            self::assertSame(204, $res->status, $name);
            self::assertSame('', $res->body);
            self::assertSame(1, $this->eventCount($name), $name);
        }
    }

    public function testClientEventCanBeLinkedToASession(): void
    {
        $id = self::idOf($this->createSession());
        $res = $this->send('POST', '/api/events', ['name' => 'paywall_view', 'session_id' => $id]);
        self::assertSame(204, $res->status);
        self::assertSame(1, $this->eventCount('paywall_view', $id));
    }

    public function testEventIsNotLinkedToAnotherPersonsSession(): void
    {
        $id = self::idOf($this->createSession());

        foreach (['другой браузер' => fn () => $this->createSession(), 'без cookie' => null] as $who => $setup) {
            $this->newBrowser();
            if ($setup !== null) {
                $setup();
            }
            $res = $this->send('POST', '/api/events', ['name' => 'paywall_view', 'session_id' => $id]);
            self::assertSame(204, $res->status, $who);
        }
        self::assertSame(0, $this->eventCount('paywall_view', $id), 'чужое прохождение к событию не привязано');
        self::assertSame(2, $this->countRows("SELECT COUNT(*) AS n FROM events WHERE name = 'paywall_view' AND session_id IS NULL"));
    }

    public function testOtherNamesAreSilentlyIgnoredWith204(): void
    {
        foreach (['quiz_start', 'quiz_finish', 'lead_captured', 'payment_success', 'subscription_cancel', 'result_view', 'anything'] as $name) {
            $res = $this->send('POST', '/api/events', ['name' => $name]);
            self::assertSame(204, $res->status, $name);
            self::assertSame(0, $this->eventCount($name), "$name с клиента не записывается");
        }
    }

    public function testUnknownSessionIdStillAnswers204(): void
    {
        $res = $this->send('POST', '/api/events', [
            'name' => 'landing_view',
            'session_id' => '00000000-0000-4000-8000-000000000000',
        ]);
        self::assertSame(204, $res->status);
    }

    public function testMalformedSessionIdStillAnswers204(): void
    {
        $res = $this->send('POST', '/api/events', ['name' => 'landing_view', 'session_id' => 'garbage']);
        self::assertSame(204, $res->status);
    }

    public function testEventNameLongerThan32CharactersIs422(): void
    {
        self::assertSame(422, $this->send('POST', '/api/events', ['name' => str_repeat('a', 33)])->status);
    }

    public function testServerEventsAreWrittenAcrossTheFunnel(): void
    {
        $paid = $this->paidSession(true);
        $id = self::idOf($paid);
        self::assertSame(200, $this->send('GET', "/api/sessions/$id/result")->status);

        self::assertSame(1, $this->eventCount('quiz_start', $id));
        self::assertSame(1, $this->eventCount('quiz_finish', $id));
        self::assertSame(1, $this->eventCount('payment_success', $id));
        self::assertSame(1, $this->eventCount('result_view', $id));
    }
}
