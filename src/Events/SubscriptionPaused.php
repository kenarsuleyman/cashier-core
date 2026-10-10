<?php

namespace CashierCore\Events;

use CashierCore\Models\Subscription;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A subscription was paused.
 */
class SubscriptionPaused
{
    use Dispatchable, SerializesModels;

    public function __construct(public Subscription $subscription)
    {
    }
}
