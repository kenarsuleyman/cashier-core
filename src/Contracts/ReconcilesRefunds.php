<?php

namespace CashierCore\Contracts;

use CashierCore\Gateway\Data\RefundLookup;
use CashierCore\Gateway\Data\RefundResult;

/**
 * A gateway whose refunds can settle later (RefundResult::pending()) and can be
 * looked up. The reconciler settles pending refunds with it when no webhook came.
 */
interface ReconcilesRefunds
{
    /**
     * The refund's current state: succeeded, pending or failed.
     * Null when the gateway has no record of it.
     */
    public function findRefund(RefundLookup $lookup): ?RefundResult;
}
