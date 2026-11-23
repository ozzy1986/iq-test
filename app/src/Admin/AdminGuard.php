<?php

declare(strict_types=1);

namespace Iq\Admin;

use Iq\Http\HttpError;
use Iq\Http\Middleware;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Route;

/**
 * Защита маршрутов администратора. Всё под /api/admin/ закрыто по умолчанию — забытая опция у нового
 * маршрута его не откроет; открыть можно только явно (['admin' => false], так сделан вход).
 * Вне префикса защиту включает ['admin' => true]. Пропущенный запрос несёт AdminSession как атрибут.
 */
final readonly class AdminGuard implements Middleware
{
    public const string PREFIX = '/api/admin/';

    public function __construct(private AdminSessions $sessions, private AdminCookie $cookie)
    {
    }

    public function process(Request $request, Route $route, \Closure $next): Response
    {
        $required = $route->options['admin'] ?? str_starts_with($route->pattern, self::PREFIX);
        if (!is_bool($required)) {
            throw new \LogicException("Маршрут {$route->pattern}: admin должен быть true или false");
        }
        if (!$required) {
            return $next($request);
        }
        $session = $this->sessions->find($request->cookies[$this->cookie->name()] ?? null);
        if ($session === null) {
            throw new HttpError(401, 'Нужен вход');
        }
        return $next($request->withAttribute($session));
    }
}
