<?php

declare(strict_types=1);

namespace Iq\Admin;

use DateTimeImmutable;

/** Действующий вход администратора. Кладётся в Request как атрибут защищённых маршрутов. */
final readonly class AdminSession
{
    public function __construct(
        /** Значение cookie: нужно, чтобы выход отозвал именно эту сессию. */
        public string $token,
        public DateTimeImmutable $expiresAt,
    ) {
    }
}
