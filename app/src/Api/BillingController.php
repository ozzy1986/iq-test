<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Analytics\EventLog;
use Iq\Billing\Billing;
use Iq\Http\HttpError;
use Iq\Http\Request;
use Iq\Infra\Uuid;
use Iq\Test\Email;
use Iq\Test\SessionLookup;
use Iq\Test\SessionView;
use Iq\Test\TestSessionRepository;

/**
 * Оплата и отмена подписки из прохождения. Деньги, блокировки и транзакцию ведёт Billing;
 * здесь — разбор запроса, проверка прохождения под блокировкой его строки и ответ SessionState.
 *
 * Прохождение отдаёт SessionLookup только владельцу (профиль из подписанной cookie),
 * поэтому оплатить или отменить чужую подписку по ссылке /t/<id> нельзя.
 */
final readonly class BillingController
{
    public const string NOT_FINISHED = 'Сначала завершите тест';
    public const string NO_SUBSCRIPTION = 'Подписки нет';

    public function __construct(
        private Billing $billing,
        private SessionLookup $lookup,
        private TestSessionRepository $sessions,
        private SessionView $view,
        private EventLog $events,
    ) {
    }

    /** @return array<string, mixed> SessionState */
    public function checkout(Request $request): array
    {
        // Почта — до поиска прохождения: так отвечала Python-версия (тело проверялось раньше обработчика).
        $email = Email::normalize($request->json()['email'] ?? null);
        // Без блокировки: нужен только профиль, а он у прохождения не меняется.
        $session = $this->lookup->forRequest($request);
        $id = $session->id;

        $result = $this->billing->checkout(
            $id,
            $session->profileId,
            $email,
            // Ключ выводит Billing из профиля и номера попытки: повтор после потерянного ответа провайдера
            // уйдёт с тем же ключом (провайдер не спишет второй раз), а повторный клик после успешной
            // оплаты провайдера не тронет вовсе — Billing под блокировкой профиля видит открытый доступ.
            null,
            beforeCharge: function () use ($request): void {
                // Статус проверяем под блокировкой строки, в той же транзакции, что и списание.
                if (!$this->lookup->forRequest($request, forUpdate: true)->isFinished()) {
                    throw HttpError::conflict(self::NOT_FINISHED);
                }
            },
            afterPaid: function () use ($id, $email): void {
                $this->sessions->setEmail($id, $email);
                $this->events->track('payment_success', $id);
            },
        );

        return $this->view->state($this->lookup->forRequest($request), $result->subscription);
    }

    /** @return array<string, mixed> SessionState */
    public function cancel(Request $request): array
    {
        $session = $this->lookup->forRequest($request);
        $subscription = $this->billing->cancel(
            $session->profileId,
            fn () => $this->events->track('subscription_cancel', $session->id),
        );
        if ($subscription === null) {
            throw HttpError::notFound(self::NO_SUBSCRIPTION);
        }
        return $this->view->state($session, $subscription);
    }
}
