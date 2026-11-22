<?php
declare(strict_types=1);

use Iq\Container;
use Iq\Http\HttpError;
use Iq\Http\Router;
use Iq\Infra\Database;

return static function (Router $r, Container $c): void {
    // Жив ли PHP, доступна ли БД, применены ли миграции (их применяет api.php до маршрутизации).
    $r->get('/api/health', static function () use ($c): array {
        try {
            $c->get(Database::class)->one('SELECT 1');
        } catch (\PDOException) {
            throw new HttpError(503, 'БД недоступна');
        }
        return ['status' => 'ok'];
    });
};
