<?php

declare(strict_types=1);

namespace Iq\Http;

/**
 * Маршруты вида «/api/sessions/{id}/answers/{qid}». Параметр — любой сегмент без «/».
 * Опции маршрута (например, корзина лимита частоты) читает middleware.
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    /** @param array<string, mixed> $options */
    public function add(string $method, string $pattern, \Closure $handler, array $options = []): void
    {
        $regex = '#^' . preg_replace('#\\\\\{([a-z_]+)\\\\\}#', '(?P<$1>[^/]+)', preg_quote($pattern, '#')) . '$#D';
        $this->routes[] = new Route(strtoupper($method), $pattern, $regex, $handler, $options);
    }

    /** @param array<string, mixed> $options */
    public function get(string $pattern, \Closure $handler, array $options = []): void
    {
        $this->add('GET', $pattern, $handler, $options);
    }

    /** @param array<string, mixed> $options */
    public function post(string $pattern, \Closure $handler, array $options = []): void
    {
        $this->add('POST', $pattern, $handler, $options);
    }

    /** @param array<string, mixed> $options */
    public function put(string $pattern, \Closure $handler, array $options = []): void
    {
        $this->add('PUT', $pattern, $handler, $options);
    }

    /**
     * Все маршруты — для тестов, которые проверяют опции безопасности по всему реестру.
     *
     * @return list<Route>
     */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * @return array{Route, array<string, string>}
     * @throws HttpError 404 — нет пути, 405 — путь есть, метода нет
     */
    public function match(string $method, string $path): array
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (preg_match($route->regex, $path, $m) !== 1) {
                continue;
            }
            if ($route->method !== $method) {
                $allowed[] = $route->method;
                continue;
            }
            $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
            return [$route, array_map('rawurldecode', $params)];
        }
        if ($allowed !== []) {
            throw new HttpError(405, 'Метод не поддерживается', ['Allow' => implode(', ', array_unique($allowed))]);
        }
        throw HttpError::notFound();
    }
}
