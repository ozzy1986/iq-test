<?php
declare(strict_types=1);

use Iq\Api\ShareController;
use Iq\Container;
use Iq\Http\Request;
use Iq\Http\Router;

return static function (Router $r, Container $c): void {
    $r->post('/api/sessions/{id}/share', static fn (Request $q) => $c->get(ShareController::class)->create($q), ['limit' => ['share', 30]]);
    // Картинку запрашивают краулеры соцсетей и мессенджеров; рисуется один раз, дальше отдаётся из кэша.
    $r->get('/api/share/{share_id}.png', static fn (Request $q) => $c->get(ShareController::class)->image($q), ['limit' => ['share_image', 120]]);
    $r->get('/api/sessions/{id}/certificate', static fn (Request $q) => $c->get(ShareController::class)->certificate($q), ['limit' => ['certificate', 20]]);
};
