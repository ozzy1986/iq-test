<?php
declare(strict_types=1);

use Iq\Api\ResultController;
use Iq\Api\SessionController;
use Iq\Container;
use Iq\Http\Request;
use Iq\Http\Router;

// Контроллеры берём из контейнера в момент запроса: так подмена сервисов (часы, провайдер) в тестах работает.
return static function (Router $r, Container $c): void {
    $r->post('/api/sessions', static fn (Request $q) => $c->get(SessionController::class)->create($q), ['limit' => [['create', 12], ['create_day', 60, 86400]], 'profile' => 'issue']);
    $r->get('/api/sessions/{id}', static fn (Request $q) => $c->get(SessionController::class)->show($q));
    $r->put('/api/sessions/{id}/answers/{question_id}', static fn (Request $q) => $c->get(SessionController::class)->answer($q), ['limit' => ['answer', 240]]);
    $r->post('/api/sessions/{id}/finish', static fn (Request $q) => $c->get(SessionController::class)->finish($q));
    $r->post('/api/sessions/{id}/lead', static fn (Request $q) => $c->get(SessionController::class)->lead($q), ['limit' => ['lead', 10]]);
    $r->get('/api/sessions/{id}/result', static fn (Request $q) => $c->get(ResultController::class)->show($q));
};
