<?php

namespace CashierCore\Events;

use CashierCore\Models\Payment;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A payment succeeded (off-session charge, on-session callback or reconciliation).
 */
class PaymentSucceeded
{
    use Dispatchable, SerializesModels;

    public function __construct(public Payment $payment)
    {
    }
}
