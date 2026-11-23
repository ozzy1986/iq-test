<?php

declare(strict_types=1);

namespace Iq\Test;

use Iq\Infra\Clock;

/**
 * Токен первого задания на главной (docs/api.md, POST /api/sessions, поле first).
 *
 * Тест целиком выводится из seed (Generator::build), и кто знает seed, тот считает все верные ответы офлайн.
 * Поэтому страница получает не seed, а непрозрачный токен: seed и время выдачи, зашифрованные и подписанные
 * libsodium secretbox (XSalsa20-Poly1305) со случайным nonce. Ключ выведен из секрета приложения с меткой
 * назначения — он не совпадает ни с одним другим ключом от того же секрета (cookie профиля и т. п.).
 *
 * Формат: base64url без «=» от nonce(24) ‖ secretbox(версия(1) ‖ seed(8, big-endian) ‖ issued_at(8)).
 * Токен живёт сутки. Повторное использование не запрещено (хранить выданные токены негде и незачем):
 * оно лишь создаёт ещё одно прохождение с теми же заданиями, верные ответы при этом не раскрываются.
 */
final readonly class FirstQuestionToken
{
    public const int TTL_SEC = 86_400;
    /** Допустимое расхождение часов между запросами (разные процессы PHP, NTP). */
    private const int SKEW_SEC = 60;
    private const int VERSION = 1;
    /** Длина токена фиксирована: 24 + 16 + 17 байт → 76 символов base64url. */
    private const string PATTERN = '/^[A-Za-z0-9_-]{76}$/D';

    private string $key;

    public function __construct(string $secret, private Clock $clock)
    {
        $this->key = hash_hmac('sha256', 'first-question-token', $secret, true);
    }

    public function issue(int $seed): string
    {
        if ($seed < 0) {
            throw new \InvalidArgumentException('seed не может быть отрицательным');
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $payload = pack('CJJ', self::VERSION, $seed, $this->clock->now()->getTimestamp());
        return rtrim(strtr(base64_encode($nonce . sodium_crypto_secretbox($payload, $nonce, $this->key)), '+/', '-_'), '=');
    }

    /** Seed из токена; подделка, чужой ключ, неверный формат, старше суток или «из будущего» — null. */
    public function open(string $token): ?int
    {
        if (preg_match(self::PATTERN, $token) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $payload = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key,
        );
        if ($payload === false || strlen($payload) !== 17) {
            return null;
        }
        $data = unpack('Cversion/Jseed/Jissued', $payload);
        if ($data === false || ($data['version'] ?? null) !== self::VERSION) {
            return null;
        }
        $seed = $data['seed'] ?? null;
        $issued = $data['issued'] ?? null;
        if (!is_int($seed) || !is_int($issued) || $seed < 0) {
            return null;
        }
        $age = $this->clock->now()->getTimestamp() - $issued;
        return $age >= -self::SKEW_SEC && $age <= self::TTL_SEC ? $seed : null;
    }
}
