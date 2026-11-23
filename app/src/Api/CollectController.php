<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Analytics\Batch;
use Iq\Analytics\Collector;
use Iq\Analytics\VisitorCookie;
use Iq\Http\Request;
use Iq\Http\Response;

/** POST /api/collect: пачка событий трекера (docs/analytics.md, §3). Всегда 204, кроме некорректной пачки. */
final readonly class CollectController
{
    public function __construct(
        private VisitorCookie $cookie,
        private Collector $collector,
        private string $ownHost,
    ) {
    }

    public function collect(Request $request): Response
    {
        $visitorId = $this->cookie->read($request->cookies);
        if ($visitorId === null) {
            // Бот без JS или запрещённые cookie: событие не к кому привязать — молча ничего не пишем.
            return Response::noContent();
        }
        $batch = Batch::fromJson($request->body, $this->ownHost);
        $this->collector->record($visitorId, $batch, $request->header('user-agent'), $request->ip);
        return Response::noContent();
    }
}
