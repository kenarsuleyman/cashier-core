<?php

namespace CashierCore\Http\Controllers;

use CashierCore\Billing\PaymentFinalizer;
use CashierCore\Billing\RefundSettler;
use CashierCore\Cashier;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\WebhookType;
use CashierCore\Events\ChargebackReceived;
use CashierCore\Events\WebhookHandled;
use CashierCore\Events\WebhookReceived;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\WebhookEvent;
use CashierCore\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gateway webhooks. They only confirm what the engine already does; the billing
 * run and callbacks work without them.
 */
class WebhookController extends Controller
{
    public function __invoke(Request $request, string $gateway, PaymentFinalizer $finalizer, RefundSettler $refunds): Response
    {
        try {
            $event = Cashier::gateway($gateway)->parseWebhook($request);
        } catch (InvalidSignature $e) {
            return new Response($e->getMessage(), 403);
        }

        WebhookReceived::dispatch($gateway, $event);

        $payment = $this->findPayment($gateway, $event);

        match ($event->type) {
            WebhookType::PaymentSucceeded => $payment && $finalizer->finalize($payment, ChargeResult::succeeded(
                $payment->idempotency_key, $event->gatewayPaymentId, $event->amount, $event->savedCard, $event->raw,
            )),
            WebhookType::PaymentFailed => $payment && $finalizer->finalize($payment, ChargeResult::failed(
                $payment->idempotency_key, 'webhook_failure', null, DeclineType::Soft, $event->gatewayPaymentId, $event->raw,
            )),
            WebhookType::Refunded, WebhookType::RefundFailed => $payment && $refunds->fromWebhook($payment, $event),
            WebhookType::Chargeback => ChargebackReceived::dispatch($gateway, $event, $payment),
            default => null,
        };

        if ($payment) {
            WebhookHandled::dispatch($gateway, $event);
        }

        return new Response('OK', 200);
    }

    protected function findPayment(string $gateway, WebhookEvent $event): ?Payment
    {
        if ($event->idempotencyKey) {
            $payment = Payment::query()->where('gateway', $gateway)->where('idempotency_key', $event->idempotencyKey)->first();

            if ($payment) {
                return $payment;
            }
        }

        return $event->gatewayPaymentId
            ? Payment::query()->where('gateway', $gateway)->where('gateway_payment_id', $event->gatewayPaymentId)->first()
            : null;
    }
}
