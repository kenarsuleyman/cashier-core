<?php

namespace CashierCore\Http\Controllers;

use CashierCore\Billing\PaymentProcessor;
use CashierCore\Gateway\Data\Money;
use CashierCore\Models\Invoice;
use CashierCore\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\View;

/**
 * Signed pay pages: the customer completes an invoice or payment that needs 3DS,
 * or pays an invoice the billing run could not collect.
 *
 * A link can be opened many times: it never starts a payment while an earlier attempt
 * was paid or may have been.
 */
class InvoicePaymentController extends Controller
{
    public function invoice(Request $request, Invoice $invoice, PaymentProcessor $processor)
    {
        if (! $invoice->isOpen() || $invoice->amount_due <= 0) {
            return response(View::make('cashier::result', ['invoice' => $invoice, 'payment' => $invoice->payments()->first()]));
        }

        if ($blocking = $processor->blockingAttempt($invoice->payments()->get())) {
            return $this->blocked($blocking);
        }

        $method = $invoice->subscription?->chargeablePaymentMethod() ?? $invoice->billable->defaultPaymentMethod();

        return $processor->beginOnSession(
            $invoice->billable,
            new Money($invoice->amount_due, $invoice->currency),
            $request->boolean('new_card') ? null : $method,
            [
                'success_url' => $request->query('success_url'),
                'cancel_url' => $request->query('cancel_url'),
                'save_card' => true,
            ],
            $invoice,
        );
    }

    public function payment(Request $request, Payment $payment, PaymentProcessor $processor)
    {
        if ($payment->invoice && $payment->invoice->isOpen()) {
            return redirect()->to($payment->invoice->payUrl([
                'success_url' => $payment->success_url,
                'cancel_url' => $payment->cancel_url,
            ]));
        }

        if ($payment->invoice) {
            return response(View::make('cashier::result', ['invoice' => $payment->invoice, 'payment' => $payment]));
        }

        if ($blocking = $processor->blockingAttempt($payment->attempts())) {
            return $this->blocked($blocking);
        }

        return $processor->retryOnSession($payment);
    }

    /**
     * No new attempt: the payment was made, or is still being looked up.
     */
    protected function blocked(Payment $payment)
    {
        return response(View::make('cashier::result', ['payment' => $payment, 'checking' => ! $payment->status->isFinal()]));
    }
}
