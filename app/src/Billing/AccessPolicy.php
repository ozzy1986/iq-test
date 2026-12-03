<?php

declare(strict_types=1);

namespace Iq\Billing;

use Iq\Infra\Clock;

/**
 * Одно место, которое решает, есть ли у профиля доступ сейчас и что ему предложить.
 * Все ответы API берут plan/offer/subscription/access отсюда, чтобы правила не разошлись.
 */
final readonly class AccessPolicy
{
    public function __construct(
        private SubscriptionRepository $subscriptions,
        private Clock $clock,
    ) {
    }

    /** Своя подписка профиля (оплата, отмена). Для решения «пускать ли» — entitlementOf / allows. */
    public function subscriptionOf(string $profileId): ?Subscription
    {
        return $this->subscriptions->findByProfile($profileId);
    }

    /** Доступ профиля сейчас: своя подписка (с фазы S9 — и подписка владельца семьи). */
    public function entitlementOf(string $profileId): Entitlement
    {
        $own = $this->subscriptionOf($profileId);
        return new Entitlement($this->hasAccess($own), $own);
    }

    /** Единственная проверка платных функций клуба. */
    public function allows(string $profileId, Feature $feature): bool
    {
        return $this->entitlementOf($profileId)->allows($feature);
    }

    public function hasAccess(?Subscription $subscription): bool
    {
        return $subscription !== null && $subscription->hasAccess($this->clock->now());
    }

    public function offer(?Subscription $subscription): Offer
    {
        return Offer::for($subscription);
    }

    /**
     * Платёжная часть SessionState из docs/api.md.
     *
     * @return array{plan: array<string, int|string>, offer: array{trial: bool, amount: int, days: int}, subscription: array<string, bool|string>|null, access: bool}
     */
    public function view(?Subscription $subscription): array
    {
        return [
            'plan' => Plan::toArray(),
            'offer' => $this->offer($subscription)->toArray(),
            'subscription' => $subscription?->toArray($this->clock->now()),
            'access' => $this->hasAccess($subscription),
        ];
    }
}
