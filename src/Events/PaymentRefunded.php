<?php

namespace CashierCore\Events;

use CashierCore\Models\Payment;
use CashierCore\Models\Refund;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A payment was (partially) refunded.
 */
class PaymentRefunded
{
    use Dispatchable, SerializesModels;

    public function __construct(public Payment $payment, public Refund $refund)
    {
    }
}
