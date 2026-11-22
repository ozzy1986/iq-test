<?php

declare(strict_types=1);

namespace Iq\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Сборка приложения падает раньше, чем прочитан конфиг (нет config.php, плохой секрет), — посетитель не должен
 * увидеть текст исключения, пути на сервере и стек: на хостинге display_errors по умолчанию может быть включён.
 */
final class BootstrapTest extends TestCase
{
    public function testConfigFailurePrintsNothingEvenWithDisplayErrorsOnInPhpIni(): void
    {
        $root = dirname(__DIR__, 2);
        $env = ['IQ_SECRET' => 'short'] + getenv();
        $cmd = [PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', '-r', 'require $argv[1];', $root . '/app/bootstrap.php'];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        self::assertNotSame(0, $code, 'плохой секрет должен остановить приложение');
        self::assertSame('', $out);
    }
}
