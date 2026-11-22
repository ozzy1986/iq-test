<?php

declare(strict_types=1);

namespace Iq\Identity;

use Iq\Http\Middleware;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Http\Route;
use Iq\Infra\Uuid;

/**
 * Профиль запроса — только из подписанной cookie. Неверная или отсутствующая cookie — профиля нет.
 * Маршрут с опцией ['profile' => 'issue'] (создание прохождения) выдаёт новый профиль,
 * если его не было, и ставит cookie в успешный ответ.
 */
final readonly class IdentityMiddleware implements Middleware
{
    public function __construct(private ProfileCookie $cookie)
    {
    }

    public function process(Request $request, Route $route, \Closure $next): Response
    {
        $profileId = $this->cookie->verify($request->cookies[$this->cookie->name()] ?? null);
        $identity = match (true) {
            $profileId !== null => new Identity($profileId),
            ($route->options['profile'] ?? null) === 'issue' => new Identity(Uuid::v4(), issued: true),
            default => null,
        };
        if ($identity === null) {
            return $next($request);
        }

        $response = $next($request->withAttribute($identity));
        if ($identity->issued && $response->status < 400) {
            $response = $response->withHeader('Set-Cookie', $this->cookie->header($identity->profileId));
        }
        return $response;
    }
}
