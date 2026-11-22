<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Analytics\EventLog;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Infra\Uuid;
use Iq\Test\SessionLookup;

/**
 * События воронки из браузера. Лишнее молча игнорируем: клиент не должен ломаться из-за аналитики.
 * К чужому прохождению событие не привязываем: оно пишется без session_id.
 */
final readonly class EventController
{
    public function __construct(private EventLog $events, private SessionLookup $lookup)
    {
    }

    public function record(Request $request): Response
    {
        $body = $request->json();
        $name = Input::string($body, 'name', 32);
        $sessionId = Input::optionalString($body, 'session_id', 36);
        if (in_array($name, EventLog::CLIENT_EVENTS, true) && ($sessionId === null || Uuid::isValid($sessionId))) {
            $this->events->track($name, $sessionId !== null && $this->lookup->owns($request, $sessionId) ? $sessionId : null);
        }
        return Response::noContent();
    }
}
