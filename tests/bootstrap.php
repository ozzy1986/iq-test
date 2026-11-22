<?php
// Загрузка тестов: автозагрузка приложения и тестов. Тестовую базу готовит Iq\Tests\TestApp.
declare(strict_types=1);

date_default_timezone_set('UTC');
require dirname(__DIR__) . '/app/vendor/autoload.php';
require dirname(__DIR__) . '/tools/vendor/autoload.php';
