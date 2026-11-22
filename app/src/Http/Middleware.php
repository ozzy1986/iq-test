<?php

declare(strict_types=1);

namespace Iq\Http;

/**
 * Обработка до и после маршрута: заголовки, лимиты, проверки. Порядок задаёт Kernel.
 * $next вызывает следующий слой; бросить HttpError — значит ответить ошибкой.
 */
interface Middleware
{
    /** @param \Closure(Request): Response $next */
    public function process(Request $request, Route $route, \Closure $next): Response;
}
