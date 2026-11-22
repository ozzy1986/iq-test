<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api;

/** POST /api/sessions/{id}/lead: почта без оплаты, валидация, событие только при смене адреса. */
final class LeadTest extends ApiTestCase
{
    public function testLeadBeforeFinishIs409(): void
    {
        $id = self::idOf($this->createSession());
        $this->assertError(
            $this->send('POST', "/api/sessions/$id/lead", ['email' => 'lead@b.ru']),
            409,
            'Сначала завершите тест',
        );
    }

    public function testInvalidLeadEmailIs422AfterFinish(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $this->assertError(
            $this->send('POST', "/api/sessions/$id/lead", ['email' => 'bad']),
            422,
            'Проверьте адрес почты',
        );
        $this->assertError(
            $this->send('POST', "/api/sessions/$id/lead", ['email' => 'a@b.c']),
            422,
            'Проверьте адрес почты',
        );
    }

    public function testLeadEmailIsSavedNormalisedWithoutPayment(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $res = $this->send('POST', "/api/sessions/$id/lead", ['email' => 'Lead@B.ru']);
        self::assertSame(200, $res->status);

        $state = $this->decode($res);
        self::assertSame('lead@b.ru', $state['lead_email']);
        self::assertFalse(self::boolAt($state, 'access'));
        self::assertNull($state['email'], 'почта для оплаты не то же самое, что почта лида');
        self::assertSame([], $this->paymentRows($id));
    }

    public function testLeadCapturedEventIsWrittenOnlyWhenTheEmailChanges(): void
    {
        $id = self::idOf($this->finishedSession(true));
        $this->send('POST', "/api/sessions/$id/lead", ['email' => 'lead@b.ru']);
        $this->send('POST', "/api/sessions/$id/lead", ['email' => 'LEAD@b.ru']);
        self::assertSame(1, $this->eventCount('lead_captured', $id));

        $this->send('POST', "/api/sessions/$id/lead", ['email' => 'other@b.ru']);
        self::assertSame(2, $this->eventCount('lead_captured', $id));
    }

    public function testLeadOnUnknownSessionIs404(): void
    {
        $this->assertError(
            $this->send('POST', '/api/sessions/nope/lead', ['email' => 'lead@b.ru']),
            404,
            'Тест не найден',
        );
    }
}
