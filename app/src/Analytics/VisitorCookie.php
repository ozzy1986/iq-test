<?php

declare(strict_types=1);

namespace Iq\Analytics;

use Iq\Infra\Uuid;

/**
 * Метка посетителя для статистики: случайный UUIDv4 в cookie. Не подписывается — это не доступ ни к чему,
 * подделка лишь испортит чужому посетителю его же статистику. Ставит её только страница (PageController).
 */
final readonly class VisitorCookie
{
    /** По https — с префиксом __Host- (то же правило и те же причины, что у ProfileCookie). */
    private const string NAME_HTTPS = '__Host-iq_v';
    private const string NAME_HTTP = 'iq_v';
    /** ~400 дней — потолок, который браузеры соблюдают для Max-Age. */
    public const int MAX_AGE = 400 * 86400;

    public function __construct(private bool $secure)
    {
    }

    /** Имя cookie — единственное место, где оно выбирается. */
    public function name(): string
    {
        return $this->secure ? self::NAME_HTTPS : self::NAME_HTTP;
    }

    /**
     * Посетитель из cookie запроса; нет cookie или она не UUIDv4 — null.
     *
     * @param array<string, string> $cookies
     */
    public function read(array $cookies): ?string
    {
        $value = $cookies[$this->name()] ?? null;
        return Uuid::isValid($value) ? $value : null;
    }

    /** Значение заголовка Set-Cookie. */
    public function header(string $visitorId): string
    {
        if (!Uuid::isValid($visitorId)) {
            throw new \InvalidArgumentException('Посетитель должен быть UUIDv4');
        }
        return $this->name() . '=' . $visitorId
            . '; Max-Age=' . self::MAX_AGE . '; Path=/; HttpOnly; SameSite=Lax'
            . ($this->secure ? '; Secure' : '');
    }
}
