<?php

declare(strict_types=1);

namespace Iq\Http\Middleware;

use Iq\Http\HttpError;
use Iq\Http\Middleware;
use Iq\Http\RateLimiter;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Route;

/** Маршрут включает лимит опцией ['limit' => ['корзина', запросов_в_минуту]]; без неё не ограничивается. */
final class RateLimit implements Middleware
{
    public function __construct(private readonly RateLimiter $limiter)
    {
    }

    public function process(Request $request, Route $route, \Closure $next): Response
    {
        $limit = $route->options['limit'] ?? null;
        if ($limit === null) {
            return $next($request);
        }
        if (!is_array($limit) || !isset($limit[0], $limit[1]) || !is_string($limit[0]) || !is_int($limit[1])) {
            throw new \LogicException("Маршрут {$route->pattern}: limit должен быть ['корзина', запросов_в_минуту]");
        }

        $retryAfter = $this->limiter->hit($limit[0], $request->ip, $limit[1]);
        if ($retryAfter !== null) {
            throw new HttpError(429, 'Слишком много запросов. Попробуйте через минуту.', ['Retry-After' => (string) $retryAfter]);
        }
        return $next($request);
    }
}
