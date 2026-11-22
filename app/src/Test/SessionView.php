<?php

declare(strict_types=1);

namespace Iq\Test;

use Iq\Billing\AccessPolicy;
use Iq\Billing\Subscription;

/**
 * SessionState из docs/api.md — единственное место, где он собирается.
 * Верных ответов и результата здесь нет никогда: результат отдаётся только эндпоинтом /result после оплаты.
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
            'profile_id' => $s->profileId,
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
            // Превью для paywall: только то, что не раскрывает сам результат.
            $out['preview'] = [
                'duration_sec' => $s->durationSec(),
                'answered' => count($s->answers),
                'total' => count($s->questions),
                'categories' => array_values(Categories::TITLES),
            ];
        }
        return $out;
    }
}
