<?php

declare(strict_types=1);

namespace Iq\Billing;

/**
 * Платёжный провайдер за абстракцией: сервис оплаты зависит от интерфейса, а не от реализации.
 * $idempotencyKey передаётся провайдеру как есть, чтобы повтор запроса не стал вторым списанием и у него.
 */
interface PaymentProvider
{
    /** Имя провайдера для payments.provider: строка платежа пишется до списания, ответа ещё нет. */
    public function name(): string;

    /**
     * Списание. Повтор с тем же ключом не списывает второй раз, а возвращает исход первого.
     *
     * @param int $amount копейки
     */
    public function charge(int $amount, string $currency, string $email, string $reference, string $idempotencyKey): Charge;

    /**
     * Исход списания с этим ключом, если провайдер его видел; null — не видел (списания не было,
     * его можно провести с тем же ключом). Нужен, чтобы довести pending-платёж после сбоя у нас,
     * не списывая второй раз.
     */
    public function status(string $idempotencyKey): ?Charge;
}
