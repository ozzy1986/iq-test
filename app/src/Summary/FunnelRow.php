<?php

declare(strict_types=1);

namespace Iq\Summary;

/** Строка daily_funnel: счётчики одной ячейки (день, источник, вариант). Накапливается по участникам. */
final class FunnelRow
{
    public int $visitors = 0;
    public int $visits = 0;
    public int $landing = 0;
    public int $quizStart = 0;
    public int $q5 = 0;
    public int $q15 = 0;
    public int $q30 = 0;
    public int $quizFinish = 0;
    public int $paywall = 0;
    public int $checkout = 0;
    public int $paid = 0;
    public int $revenue = 0;

    public function __construct(
        public readonly string $day,
        public readonly string $source,
        public readonly string $variantKey,
        public readonly string $variant,
    ) {
    }

    public function add(Person $p): void
    {
        $this->visitors += $p->visitor ? 1 : 0;
        $this->visits += $p->visits;
        $this->landing += $p->landing ? 1 : 0;
        $this->quizStart += $p->quizStart ? 1 : 0;
        $this->q5 += $p->q5 ? 1 : 0;
        $this->q15 += $p->q15 ? 1 : 0;
        $this->q30 += $p->q30 ? 1 : 0;
        $this->quizFinish += $p->quizFinish ? 1 : 0;
        $this->paywall += $p->paywall ? 1 : 0;
        $this->checkout += $p->checkout ? 1 : 0;
        $this->paid += $p->paid ? 1 : 0;
        $this->revenue += $p->revenue;
    }

    /**
     * Значения в порядке колонок daily_funnel.
     *
     * @return list<int|string>
     */
    public function values(): array
    {
        return [
            $this->day, $this->source, $this->variantKey, $this->variant,
            $this->visitors, $this->visits, $this->landing, $this->quizStart, $this->q5, $this->q15, $this->q30,
            $this->quizFinish, $this->paywall, $this->checkout, $this->paid, $this->revenue,
        ];
    }
}
