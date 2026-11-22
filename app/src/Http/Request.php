<?php

declare(strict_types=1);

namespace Iq\Http;

/** Входящий запрос. Неизменяемый: параметры маршрута и атрибуты добавляются копией (withParams, withAttribute). */
final readonly class Request
{
    /**
     * @param array<string, string> $headers  имена в нижнем регистре
     * @param array<string, string> $query
     * @param array<string, string> $cookies
     * @param array<string, string> $params   параметры маршрута, например {id}
     * @param array<class-string, object> $attributes  данные от middleware (например, Identity), ключ — класс
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $headers = [],
        public string $body = '',
        public array $query = [],
        public array $cookies = [],
        public string $ip = '',
        public array $params = [],
        public array $attributes = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($value) && str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($_SERVER[$key]) && is_string($_SERVER[$key]) && $_SERVER[$key] !== '') {
                $headers[$name] = $_SERVER[$key];
            }
        }
        $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
        $path = parse_url($uri, PHP_URL_PATH);

        return new self(
            method: strtoupper(is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET'),
            path: is_string($path) && $path !== '' ? $path : '/',
            headers: $headers,
            body: (string) file_get_contents('php://input', length: 65536),
            query: self::strings($_GET),
            cookies: self::strings($_COOKIE),
            ip: is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '',
        );
    }

    /**
     * Только пары «строка → строка»: массивы в query/cookie (a[]=1) отбрасываем.
     *
     * @param array<mixed> $raw
     * @return array<string, string>
     */
    private static function strings(array $raw): array
    {
        $out = [];
        foreach ($raw as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function param(string $name): string
    {
        return $this->params[$name] ?? '';
    }

    /** @param array<string, string> $params */
    public function withParams(array $params): self
    {
        return new self($this->method, $this->path, $this->headers, $this->body, $this->query, $this->cookies, $this->ip, $params, $this->attributes);
    }

    /** Копия запроса с объектом от middleware; объект того же класса заменяется. */
    public function withAttribute(object $value): self
    {
        $attributes = [$value::class => $value] + $this->attributes;
        return new self($this->method, $this->path, $this->headers, $this->body, $this->query, $this->cookies, $this->ip, $this->params, $attributes);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T|null
     */
    public function attribute(string $class): ?object
    {
        $value = $this->attributes[$class] ?? null;
        return $value instanceof $class ? $value : null;
    }

    /**
     * Тело как JSON-объект. Пустое тело — пустой объект (как необязательное тело в FastAPI).
     *
     * @return array<string, mixed>
     */
    public function json(): array
    {
        if (trim($this->body) === '') {
            return [];
        }
        try {
            $data = json_decode($this->body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw HttpError::unprocessable('Некорректный JSON');
        }
        if ($data === null) {
            return [];
        }
        if (!is_array($data) || array_is_list($data) && $data !== []) {
            throw HttpError::unprocessable('Ожидается JSON-объект');
        }
        /** @var array<string, mixed> $data */
        return $data;
    }
}
