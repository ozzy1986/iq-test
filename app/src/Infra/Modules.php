<?php

declare(strict_types=1);

namespace Iq\Infra;

use Iq\Container;
use Iq\Http\Middleware;
use Iq\Http\Router;

/**
 * Загрузка модулей из папок app/services, app/routes и списка app/middleware.php.
 * Каждый модуль — отдельный файл, поэтому параллельные задачи не правят общий файл.
 */
final class Modules
{
    public static function services(string $dir, Container $c): void
    {
        foreach (self::files($dir) as $file) {
            $register = require $file;
            if (!$register instanceof \Closure) {
                throw new \LogicException("$file должен вернуть function (Container \$c): void");
            }
            $register($c);
        }
    }

    public static function routes(string $dir, Router $router, Container $c): void
    {
        foreach (self::files($dir) as $file) {
            $register = require $file;
            if (!$register instanceof \Closure) {
                throw new \LogicException("$file должен вернуть function (Router \$r, Container \$c): void");
            }
            $register($router, $c);
        }
    }

    /** @return list<Middleware> */
    public static function middleware(string $file, Container $c): array
    {
        $ids = require $file;
        if (!is_array($ids)) {
            throw new \LogicException("$file должен вернуть список классов middleware");
        }
        $out = [];
        foreach ($ids as $id) {
            if (!is_string($id) || !is_a($id, Middleware::class, true)) {
                throw new \LogicException('Не middleware: ' . var_export($id, true));
            }
            $out[] = $c->get($id);
        }
        return $out;
    }

    /** @return list<string> */
    private static function files(string $dir): array
    {
        $files = glob($dir . '/*.php') ?: [];
        sort($files);
        return $files;
    }
}
