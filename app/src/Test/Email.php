<?php

declare(strict_types=1);

namespace Iq\Test;

use Iq\Http\HttpError;

/** Почта из тела запроса: обрезаем пробелы, приводим к нижнему регистру, проверяем форму. Общая для лида и оплаты. */
final class Email
{
    public const string INVALID = 'Проверьте адрес почты';
    private const int MAX_LENGTH = 254;
    private const string PATTERN = '/^[^@\s]+@[^@\s]+\.[^@\s]{2,}$/u';

    public static function normalize(mixed $value): string
    {
        if (!is_string($value) || mb_strlen($value) > self::MAX_LENGTH) {
            throw HttpError::unprocessable(self::INVALID);
        }
        $email = mb_strtolower(trim($value));
        if (preg_match(self::PATTERN, $email) !== 1) {
            throw HttpError::unprocessable(self::INVALID);
        }
        return $email;
    }
}
