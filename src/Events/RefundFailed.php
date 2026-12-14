<?php

namespace CashierCore\Events;

use CashierCore\Models\Payment;
use CashierCore\Models\Refund;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A refund the gateway had accepted as pending was later rejected.
 */
class RefundFailed
{
    use Dispatchable, SerializesModels;

    public function __construct(public Payment $payment, public Refund $refund)
    {
    }
}
