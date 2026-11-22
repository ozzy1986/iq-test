<?php

declare(strict_types=1);

namespace Iq\Billing;

enum SubscriptionStatus: string
{
    case Active = 'active';
    case Canceled = 'canceled';
}
