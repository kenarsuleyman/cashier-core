<?php

namespace CashierCore\Exceptions;

use CashierCore\Models\Payment;
use RuntimeException;

/**
 * A charge did not succeed: it was declined, or the customer must complete 3DS.
 * When it requires action, redirect the customer to $exception->payment->payUrl().
 */
class IncompletePayment extends RuntimeException
{
    public function __construct(public readonly Payment $payment, string $message)
    {
        parent::__construct($message);
    }

    public static function failed(Payment $payment): static
    {
        return new static($payment, $payment->failure_message ?: 'The payment was declined.');
    }

    public static function actionRequired(Payment $payment): static
    {
        return new static($payment, 'The payment requires additional authentication (3D Secure).');
    }

    public static function unknown(Payment $payment): static
    {
        return new static($payment, 'The payment outcome is not known yet; it will be reconciled automatically.');
    }

    public function requiresAction(): bool
    {
        return $this->payment->requiresAction();
    }
}
