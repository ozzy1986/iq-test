<?php

declare(strict_types=1);

namespace Iq\Identity;

use Iq\Infra\Uuid;

/**
 * Профиль посетителя в cookie: «<uuid>.<HMAC-SHA256(uuid) в base64url без «=»>».
 * Подделать чужой профиль без секрета нельзя; профиль выдаёт только сервер.
 *
 * Ключ выводится из общего секрета с меткой назначения: подпись cookie не совпадёт
 * ни с одной другой подписью тем же секретом (будущие ссылки входа, токены и т. п.).
 */
final readonly class ProfileCookie
{
    /**
     * По https имя с префиксом __Host-: браузер примет такую cookie только с Secure, Path=/ и без Domain,
     * так что соседний поддомен не подсунет (cookie tossing) и не затенит профиль. По http (локальная разработка)
     * браузеры __Host- без Secure отвергают, поэтому там имя простое.
     */
    private const string NAME_HTTPS = '__Host-iq_p';
    private const string NAME_HTTP = 'iq_p';
    /** ~400 дней — потолок, который браузеры соблюдают для Max-Age. */
    public const int MAX_AGE = 400 * 86400;

    /** Ровно одна запись: base64url без выравнивания, 43 символа для 32 байт подписи. */
    private const string PATTERN = '/^([0-9a-f-]{36})\.([A-Za-z0-9_-]{43})$/D';

    private string $key;

    public function __construct(string $secret, private bool $secure)
    {
        $this->key = hash_hmac('sha256', 'profile-cookie', $secret, true);
    }

    /** Имя cookie — единственное место, где оно выбирается. */
    public function name(): string
    {
        return $this->secure ? self::NAME_HTTPS : self::NAME_HTTP;
    }

    public function sign(string $profileId): string
    {
        if (!Uuid::isValid($profileId)) {
            throw new \InvalidArgumentException('Профиль должен быть UUIDv4');
        }
        return $profileId . '.' . $this->mac($profileId);
    }

    /** Профиль из значения cookie; любая неточность (формат, подпись) — null. */
    public function verify(?string $value): ?string
    {
        if ($value === null || preg_match(self::PATTERN, $value, $m) !== 1 || !Uuid::isValid($m[1])) {
            return null;
        }
        return hash_equals($this->mac($m[1]), $m[2]) ? $m[1] : null;
    }

    /** Значение заголовка Set-Cookie. Secure — когда сайт работает по https (то же правило, что у HSTS). */
    public function header(string $profileId): string
    {
        return $this->name() . '=' . $this->sign($profileId)
            . '; Max-Age=' . self::MAX_AGE . '; Path=/; HttpOnly; SameSite=Lax'
            . ($this->secure ? '; Secure' : '');
    }

    private function mac(string $profileId): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', $profileId, $this->key, true)), '+/', '-_'), '=');
    }
}
