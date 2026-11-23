<?php

declare(strict_types=1);

namespace Iq\Http\Middleware;

use Iq\Http\HttpError;
use Iq\Http\Middleware;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Route;

/**
 * Тела запросов у нас крошечные (JSON из пары полей), поэтому больше 4 КБ не принимаем.
 * Маршрут может поднять предел опцией ['max_body' => байт] (пачка событий трекера — 16 КБ).
 * Проверяем и заголовок, и фактическую длину: заголовку верить нельзя.
 */
final class BodyLimit implements Middleware
{
    public const int MAX_BYTES = 4096;

    public function process(Request $request, Route $route, \Closure $next): Response
    {
        if (!in_array($request->method, ['POST', 'PUT', 'PATCH'], true)) {
            return $next($request);
        }
        $max = $route->options['max_body'] ?? self::MAX_BYTES;
        if (!is_int($max) || $max < 1) {
            throw new \LogicException("Маршрут {$route->pattern}: max_body должен быть положительным целым");
        }

        $length = $request->header('content-length');
        if ($length === null && $request->header('transfer-encoding') !== null) {
            // Без длины мы не можем отсечь большое тело заранее.
            throw new HttpError(411, 'Нужен заголовок Content-Length');
        }
        if ($length !== null && (preg_match('/^\d{1,10}$/D', $length) !== 1 || (int) $length > $max)) {
            throw new HttpError(413, 'Слишком большой запрос');
        }
        if (strlen($request->body) > $max) {
            throw new HttpError(413, 'Слишком большой запрос');
        }
        return $next($request);
    }
}
