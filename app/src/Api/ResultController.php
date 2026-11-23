<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Analytics\EventLog;
use Iq\Billing\AccessPolicy;
use Iq\Http\HttpError;
use Iq\Http\Request;
use Iq\Infra\Time;
use Iq\Result\Figures;
use Iq\Scoring\Scorer;
use Iq\Test\Categories;
use Iq\Test\SessionLookup;
use Iq\Test\TestSessionRepository;

/** Платный отчёт: результат, разбор и динамика профиля. Открывается только при действующей подписке. */
final readonly class ResultController
{
    public function __construct(
        private SessionLookup $lookup,
        private TestSessionRepository $sessions,
        private AccessPolicy $access,
        private EventLog $events,
    ) {
    }

    /** @return array<string, mixed> */
    public function show(Request $request): array
    {
        $session = $this->lookup->forRequest($request);
        if (!$session->isFinished()) {
            throw HttpError::conflict('Тест ещё не завершён');
        }
        $subscription = $this->access->subscriptionOf($session->profileId);
        if (!$this->access->hasAccess($subscription) || $subscription === null) {
            throw new HttpError(402, 'Результат доступен по подписке');
        }
        $breakdown = $session->breakdown;
        $iq = $session->iq;
        $margin = $session->iqMargin;
        $percentile = $session->percentile;
        $correct = $session->correct;
        if ($breakdown === null || $iq === null || $margin === null || $percentile === null || $correct === null) {
            throw new \LogicException('У завершённого прохождения нет результата');
        }

        $this->events->track('result_view', $session->id);
        $seconds = $session->durationSec();
        $total = count($session->questions);

        $rows = [];
        foreach (Categories::TITLES as $key => $title) {
            $rows[] = ['key' => $key, 'title' => $title, ...$breakdown[$key]];
        }
        $history = [];
        foreach ($this->sessions->finishedByProfile($session->profileId) as $attempt) {
            $history[] = [
                'id' => $attempt['id'],
                'finished_at' => Time::toIso($attempt['finished_at']),
                'iq' => $attempt['iq'],
                'current' => $attempt['id'] === $session->id,
            ];
        }

        return [
            'iq' => $iq,
            'margin' => $margin,
            'percentile' => $percentile,
            'level' => Scorer::levelFor($iq),
            'correct' => $correct,
            'total' => $total,
            'duration_sec' => $seconds,
            'breakdown' => $rows,
            'insights' => Scorer::insights($breakdown, $seconds, $total),
            'review' => Scorer::review($session->questions, $session->answers),
            'history' => $history,
            'figures' => Figures::pick($iq, $session->id),
            'subscription' => $this->access->view($subscription)['subscription'],
        ];
    }
}
