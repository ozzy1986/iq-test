<?php
// Порядок middleware для всех запросов API: первый в списке — самый внешний слой.
declare(strict_types=1);

use Iq\Admin\AdminGuard;
use Iq\Http\Middleware\BodyLimit;
use Iq\Http\Middleware\FeatureGate;
use Iq\Http\Middleware\OriginCheck;
use Iq\Http\Middleware\RateLimit;
use Iq\Identity\IdentityMiddleware;

return [
    FeatureGate::class,         // выключенная флагом функция — 404, как несуществующий путь
    BodyLimit::class,
    OriginCheck::class,
    RateLimit::class,
    IdentityMiddleware::class,  // профиль из подписанной cookie; после лимита — отклонённые запросы профилей не выдают
    AdminGuard::class,          // /api/admin/* (кроме входа) — только с действующей сессией администратора
];
