<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

/** Общий журнал для тестовых провайдера и слушателя: в каком порядке и в какой транзакции шли шаги оплаты. */
final class CallLog
{
    /** @var list<string> */
    public array $lines = [];

    public function add(string $line): void
    {
        $this->lines[] = $line;
    }
}
