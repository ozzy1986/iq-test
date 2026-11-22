<?php

declare(strict_types=1);

namespace Iq\Http\Middleware;

use Iq\Http\HttpError;
use Iq\Http\Middleware;
use Iq\Http\RateLimiter;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Route;

/**
 * Маршрут включает лимит опцией ['limit' => ['корзина', запросов]] (окно — минута) или
 * ['limit' => [['корзина', запросов, секунд_окна], …]] — несколько лимитов подряд; без опции не ограничивается.
 * Лимиты проверяются по порядку и останавливаются на первом превышенном: запрос, отклонённый минутным лимитом,
 * суточный не расходует.
 */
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

        foreach (self::limits($limit, $route) as [$bucket, $max, $window]) {
            $retryAfter = $this->limiter->hit($bucket, $request->ip, $max, $window);
            if ($retryAfter !== null) {
                throw new HttpError(429, 'Слишком много запросов. Попробуйте через минуту.', ['Retry-After' => (string) $retryAfter]);
            }
        }
        return $next($request);
    }

    /** @return list<array{string, int, int}> */
    private static function limits(mixed $option, Route $route): array
    {
        $list = is_array($option) && isset($option[0]) && is_string($option[0]) ? [$option] : $option;
        $out = [];
        foreach (is_array($list) ? $list : [] as $one) {
            $bucket = is_array($one) ? ($one[0] ?? null) : null;
            $max = is_array($one) ? ($one[1] ?? null) : null;
            $window = is_array($one) ? ($one[2] ?? RateLimiter::MINUTE) : null;
            if (!is_string($bucket) || !is_int($max) || !is_int($window) || $window < 1) {
                throw new \LogicException("Маршрут {$route->pattern}: limit должен быть ['корзина', запросов, секунд_окна?] или их список");
            }
            $out[] = [$bucket, $max, $window];
        }
        if ($out === []) {
            throw new \LogicException("Маршрут {$route->pattern}: limit пуст");
        }
        return $out;
    }
}
