<?php

declare(strict_types=1);

namespace Iq\Admin;

/** password_verify: время сравнения не зависит от того, сколько символов совпало. */
final readonly class NativePasswordVerifier implements PasswordVerifier
{
    public function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }
}
