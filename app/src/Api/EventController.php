<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Analytics\EventLog;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Infra\Uuid;

/** События воронки из браузера. Лишнее молча игнорируем: клиент не должен ломаться из-за аналитики. */
final readonly class EventController
{
    public function __construct(private EventLog $events)
    {
    }

    public function record(Request $request): Response
    {
        $body = $request->json();
        $name = Input::string($body, 'name', 32);
        $sessionId = Input::optionalString($body, 'session_id', 36);
        if (in_array($name, EventLog::CLIENT_EVENTS, true) && ($sessionId === null || Uuid::isValid($sessionId))) {
            $this->events->track($name, $sessionId);
        }
        return Response::noContent();
    }
}
