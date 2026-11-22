<?php

declare(strict_types=1);

namespace Iq\Http;

use Iq\Infra\Logger;
use Throwable;

/**
 * Запрос → маршрут → middleware → обработчик → ответ.
 * Любая ошибка превращается в {"detail": ...}; непредвиденные — в нейтральный 500 и запись в журнал.
 */
final class Kernel
{
    /** @param list<Middleware> $middleware */
    public function __construct(
        private readonly Router $router,
        private readonly array $middleware,
        private readonly Logger $logger,
        private readonly SecurityHeaders $securityHeaders,
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            [$route, $params] = $this->router->match($request->method, $request->path);
            $request = $request->withParams($params);
            $response = $this->pipeline($route)($request);
        } catch (HttpError $e) {
            $response = Response::error($e);
        } catch (Throwable $e) {
            $this->logger->error('unhandled', [
                'error' => $e::class . ': ' . $e->getMessage(),
                'at' => $e->getFile() . ':' . $e->getLine(),
                'method' => $request->method,
                'path' => $request->path,
            ]);
            $response = Response::error(new HttpError(500, 'Внутренняя ошибка. Попробуйте ещё раз.'));
        }
        return $this->securityHeaders->api($response);
    }

    /** @return \Closure(Request): Response */
    private function pipeline(Route $route): \Closure
    {
        $next = static function (Request $request) use ($route): Response {
            $result = ($route->handler)($request);
            return $result instanceof Response ? $result : Response::json($result);
        };
        foreach (array_reverse($this->middleware) as $layer) {
            $inner = $next;
            $next = static fn (Request $request): Response => $layer->process($request, $route, $inner);
        }
        return $next;
    }
}
