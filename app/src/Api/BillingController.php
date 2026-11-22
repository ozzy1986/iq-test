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
 * Профиль берётся из прохождения, id прохождения — из адреса. Что прохождение принадлежит
 * именно этому браузеру, пока не проверяется (подписанная cookie профиля — задача 2.13).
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
        $session = $this->lookup->get($request->param('id'));
        $id = $session->id;

        $result = $this->billing->checkout(
            $id,
            $session->profileId,
            $email,
            // Новый ключ на каждый запрос: повторный клик не спишет дважды, потому что Billing
            // под блокировкой профиля сперва видит уже открытый доступ.
            Uuid::v4(),
            beforeCharge: function () use ($id): void {
                // Статус проверяем под блокировкой строки, в той же транзакции, что и списание.
                if (!$this->lookup->get($id, forUpdate: true)->isFinished()) {
                    throw HttpError::conflict(self::NOT_FINISHED);
                }
            },
            afterPaid: function () use ($id, $email): void {
                $this->sessions->setEmail($id, $email);
                $this->events->track('payment_success', $id);
            },
        );

        return $this->view->state($this->lookup->get($id), $result->subscription);
    }

    /** @return array<string, mixed> SessionState */
    public function cancel(Request $request): array
    {
        $session = $this->lookup->get($request->param('id'));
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
