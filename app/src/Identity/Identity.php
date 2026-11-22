<?php

declare(strict_types=1);

namespace Iq\Identity;

/**
 * Кто прислал запрос: профиль из подписанной cookie (или только что выданный).
 * Кладётся в Request как атрибут; нет атрибута — посетитель без профиля.
 */
final readonly class Identity
{
    public function __construct(
        public string $profileId,
        /** Профиль выдан этим запросом — ответ должен установить cookie. */
        public bool $issued = false,
    ) {
    }

    public function owns(string $profileId): bool
    {
        return hash_equals($this->profileId, $profileId);
    }
}
