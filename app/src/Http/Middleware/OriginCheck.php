<?php

declare(strict_types=1);

namespace Iq\Http\Middleware;

use Iq\Http\HttpError;
use Iq\Http\Middleware;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Route;
use Iq\Infra\Config;

/** Защита от CSRF: изменяющие запросы принимаем только со страниц нашего сайта. */
final class OriginCheck implements Middleware
{
    public function __construct(private readonly Config $config)
    {
    }

    public function process(Request $request, Route $route, \Closure $next): Response
    {
        if (in_array($request->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && $request->header('origin') !== $this->config->origin) {
            throw new HttpError(403, 'Запрос отклонён');
        }
        return $next($request);
    }
}
