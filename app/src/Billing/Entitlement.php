<?php

declare(strict_types=1);

namespace Iq\Billing;

/**
 * Есть ли у профиля подписка сейчас и откуда: своя ($own) или владельца семьи ($viaOwnerId, фаза S9).
 * Один снимок на запрос: экрану, которому нужно несколько проверок, хватает одного обращения к БД.
 */
final readonly class Entitlement
{
    public function __construct(
        public bool $active,
        /** Своя подписка, даже истёкшая: ею пользуется оплата и экран управления подпиской. */
        public ?Subscription $own,
        public ?string $viaOwnerId = null,
    ) {
    }

    /** Сейчас все платные функции требуют действующей подписки; различия по функциям добавятся здесь. */
    public function allows(Feature $feature): bool
    {
        return $this->active;
    }
}
