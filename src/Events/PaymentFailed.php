<?php

namespace CashierCore\Events;

use CashierCore\Models\Payment;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A payment failed. For subscription renewals see SubscriptionPaymentFailed.
 */
class PaymentFailed
{
    use Dispatchable, SerializesModels;

    public function __construct(public Payment $payment)
    {
    }
}
