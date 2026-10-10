<?php

namespace CashierCore\Events;

use CashierCore\Models\Subscription;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A subscription was canceled (immediately, at the end of its grace period, or after failed payments).
 */
class SubscriptionCanceled
{
    use Dispatchable, SerializesModels;

    public function __construct(public Subscription $subscription)
    {
    }
}
