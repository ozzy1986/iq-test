<?php
/**
 * Сборка приложения. Подключается из public_html/*.php, cron-скриптов и тестов.
 * Возвращает контейнер со всеми сервисами; маршруты — в app/routes/*.php, сервисы — в app/services/*.php.
 */
declare(strict_types=1);

use Iq\Container;
use Iq\Infra\Config;

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

$root = dirname(__DIR__);
require __DIR__ . '/vendor/autoload.php';

$config = Config::load($root);
ini_set('display_errors', $config->isProd() ? '0' : '1');
ini_set('log_errors', '1');
error_reporting(E_ALL);

$container = new Container();
$container->instance(Config::class, $config);
Iq\Infra\Modules::services(__DIR__ . '/services', $container);

return $container;
