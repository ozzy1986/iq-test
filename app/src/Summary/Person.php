<?php

declare(strict_types=1);

namespace Iq\Summary;

/** Участник воронки за день (посетитель или прохождение без cookie): какие шаги он прошёл. */
final class Person
{
    public bool $visitor = false;
    public int $visits = 0;
    public bool $landing = false;
    public bool $quizStart = false;
    public bool $q5 = false;
    public bool $q15 = false;
    public bool $q30 = false;
    public bool $quizFinish = false;
    public bool $paywall = false;
    public bool $checkout = false;
    public bool $paid = false;
    public int $revenue = 0;
}
