<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Http\HttpError;

/** Тело POST …/checkout: только почта. Сумму клиент не передаёт — её берём из тарифа. */
final readonly class CheckoutInput
{
    public const string BAD_EMAIL = 'Проверьте адрес почты';

    /** Как clean_email в Python-версии: без пробелов по краям, в нижнем регистре, ≤ 254 символов (размер столбца). */
    private const int MAX_EMAIL = 254;

    private const string EMAIL_RE = '/^[^@\s]+@[^@\s]+\.[^@\s]{2,}$/uD';

    /**
     * @param array<string, mixed> $body
     * @throws HttpError 422, если почты нет или она не похожа на адрес
     */
    public static function email(array $body): string
    {
        $raw = $body['email'] ?? null;
        if (!is_string($raw)) {
            throw HttpError::unprocessable(self::BAD_EMAIL);
        }
        $email = mb_strtolower(trim($raw), 'UTF-8');
        if (mb_strlen($email, 'UTF-8') > self::MAX_EMAIL || preg_match(self::EMAIL_RE, $email) !== 1) {
            throw HttpError::unprocessable(self::BAD_EMAIL);
        }
        return $email;
    }
}
