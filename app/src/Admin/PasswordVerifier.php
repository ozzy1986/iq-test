<?php

declare(strict_types=1);

namespace Iq\Admin;

/** Проверка пароля по хэшу. Отдельный интерфейс — чтобы тесты могли считать проверки (лимит — до них). */
interface PasswordVerifier
{
    public function verify(string $password, string $hash): bool;
}
