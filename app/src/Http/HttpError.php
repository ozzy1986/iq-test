<?php

declare(strict_types=1);

namespace Iq\Http;

/** Ошибка, которую можно показать человеку: превращается в {"detail": "..."} с нужным кодом. */
final class HttpError extends \RuntimeException
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly string $detail,
        public readonly array $headers = [],
    ) {
        parent::__construct($detail, $status);
    }

    public static function notFound(string $detail = 'Не найдено'): self
    {
        return new self(404, $detail);
    }

    public static function unprocessable(string $detail): self
    {
        return new self(422, $detail);
    }

    public static function conflict(string $detail): self
    {
        return new self(409, $detail);
    }
}
