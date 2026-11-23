<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

use Iq\Billing\Charge;
use Iq\Billing\PaymentProvider;

/**
 * Провайдер для теста гонки: каждое списание дописывает строку в общий файл (процессы разные,
 * память общая только на диске) и «думает» заметное время, чтобы запросы точно пересеклись.
 */
final readonly class SlowRecordingProvider implements PaymentProvider
{
    public function __construct(private string $logFile, private int $delayMicros)
    {
    }

    public function name(): string
    {
        return 'mock';
    }

    public function charge(int $amount, string $currency, string $email, string $reference, string $idempotencyKey): Charge
    {
        file_put_contents($this->logFile, "$amount $idempotencyKey\n", FILE_APPEND | LOCK_EX);
        usleep($this->delayMicros);
        return new Charge('mock', true, null);
    }

    public function status(string $idempotencyKey): ?Charge
    {
        $log = (string) file_get_contents($this->logFile);
        return str_contains($log, " $idempotencyKey\n") ? new Charge('mock', true, null) : null;
    }
}
