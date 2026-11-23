<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Api\Admin;

use Iq\Admin\PasswordVerifier;

/** Считает проверки пароля: так видно, что лимит частоты срабатывает до password_verify. */
final class CountingVerifier implements PasswordVerifier
{
    public int $calls = 0;

    public function __construct(private readonly PasswordVerifier $inner)
    {
    }

    public function verify(string $password, string $hash): bool
    {
        $this->calls++;
        return $this->inner->verify($password, $hash);
    }
}
