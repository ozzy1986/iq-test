<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Analytics\EventLog;
use Iq\Analytics\QuestionTimings;
use Iq\Analytics\VisitorCookie;
use Iq\Billing\AccessPolicy;
use Iq\Http\HttpError;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Identity\Identity;
use Iq\Infra\Clock;
use Iq\Infra\Database;
use Iq\Infra\Uuid;
use Iq\Scoring\CalibrationRepository;
use Iq\Scoring\Scorer;
use Iq\Test\Email;
use Iq\Test\Generator;
use Iq\Test\Rng;
use Iq\Test\SessionLookup;
use Iq\Test\SessionStatus;
use Iq\Test\SessionView;
use Iq\Test\TestSession;
use Iq\Test\TestSessionRepository;

/** Прохождение теста: создать, ответить, завершить, оставить почту. Изменения — под блокировкой строки. */
final readonly class SessionController
{
    public function __construct(
        private Database $db,
        private TestSessionRepository $sessions,
        private SessionLookup $lookup,
        private SessionView $view,
        private AccessPolicy $access,
        private EventLog $events,
        private CalibrationRepository $calibration,
        private Clock $clock,
        private VisitorCookie $visitor,
        private QuestionTimings $timings,
    ) {
    }

    public function create(Request $request): Response
    {
        // Тело по-прежнему разбирается (некорректный JSON — 422), но profile_id из него не берётся:
        // профиль выдаёт сервер в подписанной cookie (IdentityMiddleware, опция маршрута 'profile' => 'issue').
        $request->json();
        $identity = $request->attribute(Identity::class)
            ?? throw new \LogicException('POST /api/sessions без профиля: нужна опция маршрута profile => issue');
        $session = new TestSession(
            id: Uuid::v4(),
            profileId: $identity->profileId,
            createdAt: $this->clock->now(),
            status: SessionStatus::Started,
            questions: Generator::build(Rng::freshSeed()),
            answers: [],
        );
        $visitorId = $this->visitor->read($request->cookies);
        $this->db->transaction(function () use ($session, $visitorId): void {
            $this->sessions->insert($session, $visitorId);
            $this->events->track('quiz_start', $session->id);
        });
        return Response::json($this->state($session), 201);
    }

    /** @return array<string, mixed> */
    public function show(Request $request): array
    {
        return $this->state($this->lookup->forRequest($request));
    }

    /** @return array{answered: int, total: int} */
    public function answer(Request $request): array
    {
        $body = $request->json();
        $option = Input::intInRange($body, 'option', 0, 9);
        $ms = self::activeMs($body);
        return $this->db->transaction(function () use ($request, $option, $ms): array {
            $session = $this->lookup->forRequest($request, forUpdate: true);
            $question = $session->question($request->param('question_id'));
            if ($question === null || $option >= count($question['options'])) {
                throw HttpError::unprocessable('Нет такого вопроса или варианта');
            }
            if ($session->isFinished()) {
                throw HttpError::conflict('Тест уже завершён');
            }
            $answers = [...$session->answers, $question['id'] => $option];
            $this->sessions->saveAnswers($session->id, $answers);
            $this->timings->add($session->id, $question['id'], $ms);
            return ['answered' => count($answers), 'total' => count($session->questions)];
        });
    }

    /** @return array<string, mixed> */
    public function finish(Request $request): array
    {
        return $this->db->transaction(function () use ($request): array {
            $session = $this->lookup->forRequest($request, forUpdate: true);
            if (!$session->isFinished()) {
                $this->complete($session);
                $session = $this->lookup->forRequest($request);
            }
            return $this->state($session);  // результата здесь нет — он за paywall
        });
    }

    /** @return array<string, mixed> */
    public function lead(Request $request): array
    {
        $email = Email::normalize($request->json()['email'] ?? null);
        return $this->db->transaction(function () use ($request, $email): array {
            $session = $this->lookup->forRequest($request, forUpdate: true);
            if (!$session->isFinished()) {
                throw HttpError::conflict('Сначала завершите тест');
            }
            if ($session->leadEmail !== $email) {
                $this->sessions->setLeadEmail($session->id, $email);
                $this->events->track('lead_captured', $session->id);
                $session = $this->lookup->forRequest($request);
            }
            return $this->state($session);
        });
    }

    /**
     * Необязательное активное время на вопросе (docs/analytics.md, §4). Дробное округляем (браузерные таймеры
     * дробные), диапазон обрезает QuestionTimings; не число — ошибка клиента.
     *
     * @param array<string, mixed> $body
     */
    private static function activeMs(array $body): ?int
    {
        $ms = $body['ms'] ?? null;
        return match (true) {
            $ms === null => null,
            is_int($ms) => $ms,
            is_float($ms) && is_finite($ms) => (int) round(max(0.0, min((float) QuestionTimings::MAX_MS, $ms))),
            default => throw HttpError::unprocessable('Поле ms: ожидалось целое число миллисекунд'),
        };
    }

    private function complete(TestSession $session): void
    {
        if (!$session->answeredAll()) {
            throw HttpError::conflict('Ответьте на все вопросы');
        }
        // Сложности уточнены по ответам прошлых участников; для неоткалиброванных типов — экспертные.
        $result = Scorer::score($session->questions, $session->answers, $this->calibration->loadDifficulties());
        $this->sessions->markFinished(
            $session->id,
            $this->clock->now(),
            $result['correct'],
            $result['iq'],
            $result['margin'],
            $result['percentile'],
            $result['breakdown'],
        );
        $this->events->track('quiz_finish', $session->id);
    }

    /** @return array<string, mixed> */
    private function state(TestSession $session): array
    {
        return $this->view->state($session, $this->access->subscriptionOf($session->profileId));
    }
}
