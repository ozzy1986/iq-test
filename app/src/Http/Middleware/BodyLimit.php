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

        $length = $request->header('content-length');
        if ($length === null && $request->header('transfer-encoding') !== null) {
            // Без длины мы не можем отсечь большое тело заранее.
            throw new HttpError(411, 'Нужен заголовок Content-Length');
        }
        if ($length !== null && (preg_match('/^\d{1,10}$/D', $length) !== 1 || (int) $length > self::MAX_BYTES)) {
            throw new HttpError(413, 'Слишком большой запрос');
        }
        if (strlen($request->body) > self::MAX_BYTES) {
            throw new HttpError(413, 'Слишком большой запрос');
        }
        return $next($request);
    }
}
