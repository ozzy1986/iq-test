<?php
// Порядок middleware для всех запросов API: первый в списке — самый внешний слой.
declare(strict_types=1);

use Iq\Http\Middleware\BodyLimit;
use Iq\Http\Middleware\OriginCheck;
use Iq\Http\Middleware\RateLimit;
use Iq\Identity\IdentityMiddleware;

return [
    BodyLimit::class,
    OriginCheck::class,
    RateLimit::class,
    IdentityMiddleware::class,  // профиль из подписанной cookie; после лимита — отклонённые запросы профилей не выдают
];
