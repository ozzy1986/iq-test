<?php

declare(strict_types=1);

namespace Iq\Share;

/** Публичный идентификатор ссылки «поделиться»: 12 случайных байт в base64url = 16 символов. */
final class ShareId
{
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
    }

    public static function isValid(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{16}$/D', $id) === 1;
    }
}
