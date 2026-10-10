<?php

namespace CashierCore\Events;

use CashierCore\Models\Payment;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A charge with an unknown outcome could not be reconciled for a long time; check it manually.
 */
class PaymentReconciliationStalled
{
    use Dispatchable, SerializesModels;

    public function __construct(public Payment $payment)
    {
    }
}
