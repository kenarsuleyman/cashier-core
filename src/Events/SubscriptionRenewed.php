<?php

namespace CashierCore\Events;

use CashierCore\Models\Invoice;
use CashierCore\Models\Subscription;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A renewal invoice of a subscription was paid.
 */
class SubscriptionRenewed
{
    use Dispatchable, SerializesModels;

    public function __construct(public Subscription $subscription, public Invoice $invoice)
    {
    }
}
