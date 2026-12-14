<?php

namespace CashierCore\Events;

use CashierCore\Models\Refund;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A pending refund could not be settled for a long time; check it manually.
 */
class RefundReconciliationStalled
{
    use Dispatchable, SerializesModels;

    public function __construct(public Refund $refund)
    {
    }
}
