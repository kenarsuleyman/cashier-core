<?php

namespace CashierCore\Http\Controllers;

use CashierCore\Billing\PaymentProcessor;
use CashierCore\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\View;

/**
 * The gateway sends the customer here (usually a cross-site POST) after 3DS or a hosted page.
 * Registered without the "web" middleware group: no session, no CSRF.
 */
class CallbackController extends Controller
{
    public function __invoke(Request $request, string $gateway, string $payment, PaymentProcessor $processor)
    {
        $payment = Payment::query()->where('gateway', $gateway)->findOrFail($payment);

        $payment = $processor->completeOnSession($payment, $request);

        $url = $payment->isSucceeded() ? $payment->success_url : ($payment->cancel_url ?? $payment->success_url);

        if ($url) {
            $separator = str_contains($url, '?') ? '&' : '?';

            return redirect()->away($url.$separator.http_build_query([
                'payment' => $payment->id,
                'success' => $payment->isSucceeded() ? 1 : 0,
            ]), 303);
        }

        return response(View::make('cashier::result', ['payment' => $payment]));
    }
}
