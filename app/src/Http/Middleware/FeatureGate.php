<?php

declare(strict_types=1);

namespace Iq\Http\Middleware;

use Iq\Http\HttpError;
use Iq\Http\Middleware;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Route;
use Iq\Infra\Config;

/**
 * Маршрут функции клуба объявляет свой флаг опцией ['feature' => 'club']. Флаг выключен — 404 «Не найдено»,
 * как у несуществующего пути: код фазы можно загрузить на сервер заранее и включить одной строкой конфига.
 * Слой самый внешний: выключенный маршрут не расходует лимиты и не проверяет тело.
 */
final readonly class FeatureGate implements Middleware
{
    public function __construct(private Config $config)
    {
    }

    public function process(Request $request, Route $route, \Closure $next): Response
    {
        $flag = $route->options['feature'] ?? null;
        if ($flag === null) {
            return $next($request);
        }
        if (!is_string($flag)) {
            throw new \LogicException("Маршрут {$route->pattern}: feature должен быть именем флага");
        }
        if (!$this->config->enabled($flag)) {
            throw HttpError::notFound();
        }
        return $next($request);
    }
}
