<?php

declare(strict_types=1);

namespace Iq\Infra;

/** Журнал в app/var/log/app-YYYY-MM-DD.log: одна JSON-строка на запись. Личных данных не пишем. */
final class Logger
{
    public function __construct(private readonly string $dir)
    {
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    private function write(string $level, string $message, array $context): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) {
            error_log("iq: нет папки журнала {$this->dir}: $message");
            return;
        }
        $line = json_encode(
            ['t' => gmdate('c'), 'level' => $level, 'msg' => $message] + $context,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
        @file_put_contents($this->dir . '/app-' . gmdate('Y-m-d') . '.log', $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
