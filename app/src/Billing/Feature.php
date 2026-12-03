<?php

declare(strict_types=1);

namespace Iq\Billing;

/**
 * Платные функции клуба (docs/PLAN-SUBSCRIPTION.md, §1). Проверка — только AccessPolicy::allows, нигде больше:
 * так граница «бесплатно / по подписке» живёт в одном месте. Бесплатные вещи проверок не содержат.
 */
enum Feature
{
    case Training;
    case Ratings;
    case StreakFreeze;
    case DuelsUnlimited;
    case WeeklyReview;
    case TestsUnlimited;
    case RefinedIq;
    case Report;
    case Family;
    case Prep;
}
