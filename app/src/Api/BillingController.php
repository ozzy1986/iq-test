<?php

declare(strict_types=1);

namespace Iq\Api;

use Iq\Analytics\EventLog;
use Iq\Billing\Billing;
use Iq\Billing\PriceChanged;
use Iq\Http\HttpError;
use Iq\Http\Request;
use Iq\Http\Response;
use Iq\Test\Email;
use Iq\Test\SessionLookup;
use Iq\Test\SessionView;

/**
 * Оплата и отмена подписки из прохождения. Деньги, блокировки и транзакции ведёт Billing;
 * здесь — разбор запроса, проверка прохождения под блокировкой его строки и ответ SessionState.
 *
 * Прохождение отдаёт SessionLookup только владельцу (профиль из подписанной cookie),
 * поэтому оплатить или отменить чужую подписку по ссылке /t/<id> нельзя.
 */
final readonly class BillingController
{
    public const string NOT_FINISHED = 'Сначала завершите тест';
    public const string NO_SUBSCRIPTION = 'Подписки нет';
    /** Верхняя граница expected_amount (копейки): отсекает мусор, а не задаёт цену. */
    private const int MAX_AMOUNT = 10_000_000;

    public function __construct(
        private Billing $billing,
        private SessionLookup $lookup,
        private SessionView $view,
        private EventLog $events,
    ) {
    }

    /**
     * SessionState — или 409 {"detail": "Цена изменилась", "offer": {...}}: сумма к оплате не та, что видел
     * человек (например, пробный по этой почте уже был). Тогда ничего не списано и не записано: клиент
     * показывает новую цену и, если человек согласен, присылает её в expected_amount.
     *
     * @return array<string, mixed>|Response
     */
    public function checkout(Request $request): array|Response
    {
        $body = $request->json();
        // Почта — до поиска прохождения: так отвечала Python-версия (тело проверялось раньше обработчика).
        $email = Email::normalize($body['email'] ?? null);
        $expected = ($body['expected_amount'] ?? null) === null ? null : Input::intInRange($body, 'expected_amount', 1, self::MAX_AMOUNT);
        // Без блокировки: нужен только профиль, а он у прохождения не меняется.
        $session = $this->lookup->forRequest($request);

        try {
            $result = $this->billing->checkout(
                $session->id,
                $session->profileId,
                $email,
                // Ключ выводит Billing из профиля и номера попытки; повтор после сбоя берёт ключ из pending-строки.
                null,
                beforeCharge: function () use ($request): void {
                    // Статус проверяем под блокировкой строки, в той же транзакции, где пишется платёж.
                    // finished — конечный статус, к подтверждению платежа он не изменится (см. Billing).
                    if (!$this->lookup->forRequest($request, forUpdate: true)->isFinished()) {
                        throw HttpError::conflict(self::NOT_FINISHED);
                    }
                },
                expectedAmount: $expected,
            );
        } catch (PriceChanged $e) {
            return Response::json(['detail' => PriceChanged::DETAIL, 'offer' => $e->offer->toArray()], 409);
        }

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
