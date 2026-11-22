<?php

declare(strict_types=1);

namespace Iq\Tests\Integration\Billing;

use Iq\Billing\Charge;
use Iq\Billing\PaymentProvider;

/**
 * Провайдер для тестов: запоминает каждое списание и отвечает так, как скажет тест.
 * Как настоящий: повтор с уже виденным ключом не списывает второй раз, status() знает исход по ключу.
 */
final class ScriptedProvider implements PaymentProvider
{
    public bool $succeed = true;
    /** @var list<array{amount: int, currency: string, email: string, reference: string, key: string}> настоящие списания */
    public array $calls = [];
    /** @var list<string> ключи, по которым спрашивали status() */
    public array $statusCalls = [];
    /** Следующий вызов «списывает», но ответ теряется (таймаут, обрыв): провайдер бросает исключение. */
    public bool $loseNextAnswer = false;
    /** Следующий вызов падает ДО списания (провайдер недоступен): ключ остаётся ему неизвестен. */
    public bool $failBeforeNextCharge = false;
    /** @var array<string, Charge> исход по ключу идемпотентности */
    private array $charges = [];

    public function name(): string
    {
        return 'scripted';
    }

    public function charge(int $amount, string $currency, string $email, string $reference, string $idempotencyKey): Charge
    {
        if ($this->failBeforeNextCharge) {
            $this->failBeforeNextCharge = false;
            throw new \RuntimeException('provider is down');
        }
        if (isset($this->charges[$idempotencyKey])) {
            return $this->charges[$idempotencyKey];
        }
        $this->calls[] = ['amount' => $amount, 'currency' => $currency, 'email' => $email, 'reference' => $reference, 'key' => $idempotencyKey];
        $charge = new Charge('scripted', $this->succeed, $this->succeed ? 'sp-' . count($this->calls) : null);
        $this->charges[$idempotencyKey] = $charge;
        if ($this->loseNextAnswer) {
            $this->loseNextAnswer = false;
            throw new \RuntimeException('provider timeout');
        }
        return $charge;
    }

    public function status(string $idempotencyKey): ?Charge
    {
        $this->statusCalls[] = $idempotencyKey;
        return $this->charges[$idempotencyKey] ?? null;
    }
}
