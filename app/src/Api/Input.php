<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Http\HttpError;

/** Проверка полей JSON-тела: любая ошибка — 422 с русским текстом. */
final class Input
{
    /** @param array<string, mixed> $body */
    public static function intInRange(array $body, string $key, int $min, int $max): int
    {
        $value = $body[$key] ?? null;
        if (!is_int($value) || $value < $min || $value > $max) {
            throw HttpError::unprocessable("Поле $key: ожидалось целое от $min до $max");
        }
        return $value;
    }

    /** @param array<string, mixed> $body */
    public static function string(array $body, string $key, int $maxLength): string
    {
        $value = $body[$key] ?? null;
        if (!is_string($value) || mb_strlen($value) > $maxLength) {
            throw HttpError::unprocessable("Поле $key: ожидалась строка до $maxLength символов");
        }
        return $value;
    }

    /** @param array<string, mixed> $body */
    public static function optionalString(array $body, string $key, int $maxLength): ?string
    {
        return ($body[$key] ?? null) === null ? null : self::string($body, $key, $maxLength);
    }
}
