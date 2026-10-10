<?php

namespace CashierCore\Events;

use CashierCore\Models\Payment;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * The customer must authenticate a payment (3DS). Send them to $payment->payUrl() or the invoice pay page.
 */
class PaymentActionRequired
{
    use Dispatchable, SerializesModels;

    public function __construct(public Payment $payment)
    {
    }
}
