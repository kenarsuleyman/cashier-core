<?php

namespace CashierCore\Events;

use CashierCore\Models\Invoice;
use CashierCore\Models\Payment;
use CashierCore\Models\Subscription;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A subscription payment failed. $nextAttemptAt is null when no automatic retry is scheduled.
 */
class SubscriptionPaymentFailed
{
    use Dispatchable, SerializesModels;

    public function __construct(public Subscription $subscription, public Invoice $invoice, public Payment $payment, public ?\Illuminate\Support\Carbon $nextAttemptAt = null)
    {
    }
}
