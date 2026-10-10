<?php

namespace CashierCore\Events;

use CashierCore\Models\Subscription;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A subscription's prices, quantities or status changed.
 */
class SubscriptionUpdated
{
    use Dispatchable, SerializesModels;

    public function __construct(public Subscription $subscription)
    {
    }
}
