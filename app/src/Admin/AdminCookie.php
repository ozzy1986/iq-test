<?php

declare(strict_types=1);

namespace Iq\Admin;

/**
 * Cookie входа администратора: значение — случайный идентификатор сессии (256 бит, base64url без «=»).
 * Сам по себе он ничего не значит: действует, только пока на сервере есть живая сессия с его HMAC.
 */
final readonly class AdminCookie
{
    /** По https — префикс __Host-: только Secure, Path=/, без Domain, соседний поддомен её не подсунет. */
    private const string NAME_HTTPS = '__Host-iq_admin';
    private const string NAME_HTTP = 'iq_admin';
    /** 12 часов; срок не продлевается — после него вход заново. */
    public const int MAX_AGE = 12 * 3600;

    /**
     * SameSite=Strict: с чужого сайта браузер cookie не отправит даже при переходе по ссылке —
     * админке не нужно открываться по внешним ссылкам, а CSRF и утечки через навигацию отрезаны.
     */
    private const string ATTRIBUTES = '; Path=/; HttpOnly; SameSite=Strict';

    public function __construct(private bool $secure)
    {
    }

    public function name(): string
    {
        return $this->secure ? self::NAME_HTTPS : self::NAME_HTTP;
    }

    public function header(string $token): string
    {
        return $this->name() . '=' . $token . '; Max-Age=' . self::MAX_AGE . self::ATTRIBUTES . $this->secureFlag();
    }

    /** Удаляет cookie в браузере (выход). */
    public function clearHeader(): string
    {
        return $this->name() . '=; Max-Age=0' . self::ATTRIBUTES . $this->secureFlag();
    }

    private function secureFlag(): string
    {
        return $this->secure ? '; Secure' : '';
    }
}
