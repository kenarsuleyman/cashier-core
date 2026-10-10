<?php

namespace CashierCore\Events;

use CashierCore\Models\Invoice;
use CashierCore\Models\Payment;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An invoice was paid.
 */
class InvoicePaid
{
    use Dispatchable, SerializesModels;

    public function __construct(public Invoice $invoice, public ?Payment $payment = null)
    {
    }
}
