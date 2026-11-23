<?php

declare(strict_types=1);

namespace Iq\Test;

use Iq\Billing\AccessPolicy;
use Iq\Billing\Subscription;

/**
 * SessionState из docs/api.md — единственное место, где он собирается.
 * Верных ответов здесь нет никогда. Из результата — только бесплатное превью (ResultPreview);
 * полный отчёт отдаётся эндпоинтом /result после оплаты.
 */
final readonly class SessionView
{
    public function __construct(private AccessPolicy $access)
    {
    }

    /** @return array<string, mixed> */
    public function state(TestSession $s, ?Subscription $subscription): array
    {
        $billing = $this->access->view($subscription);
        $out = [
            'id' => $s->id,
            'status' => $s->status->value,
            'questions' => Generator::publicQuestions($s->questions),
            'answers' => $s->answers === [] ? new \stdClass() : $s->answers,
            'plan' => $billing['plan'],
            'offer' => $billing['offer'],
            'subscription' => $billing['subscription'],
            'access' => $billing['access'],
            'email' => $s->email,
            'lead_email' => $s->leadEmail,
        ];
        if ($s->isFinished()) {
            // Одинаково с подпиской и без: платные данные живут только в /result, состояние их не несёт никогда.
            $out['preview'] = ResultPreview::of($s);
        }
        return $out;
    }
}
