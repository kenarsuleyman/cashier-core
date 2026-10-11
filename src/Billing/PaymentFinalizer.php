<?php

namespace CashierCore\Billing;

use CashierCore\Enums\ChargeStatus;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\InvoiceStatus;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Events\PaymentActionRequired;
use CashierCore\Events\PaymentFailed;
use CashierCore\Events\PaymentSucceeded;
use CashierCore\Events\SubscriptionPaymentFailed;
use CashierCore\Events\SubscriptionRenewed;
use CashierCore\Events\SubscriptionUpdated;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Models\Invoice;
use CashierCore\Models\Payment;
use CashierCore\Models\PaymentMethod;
use CashierCore\Models\Subscription;
use Illuminate\Support\Facades\DB;

/**
 * Applies a gateway outcome to a payment, its invoice and subscription.
 *
 * Idempotent: a payment that already reached a final status is never changed again,
 * so callbacks, webhooks and reconciliation may all report the same outcome.
 */
class PaymentFinalizer
{
    public function __construct(protected InvoiceBuilder $invoices)
    {
    }

    public function finalize(Payment $payment, ChargeResult $result): Payment
    {
        $events = [];

        DB::transaction(function () use ($payment, $result, &$events) {
            $payment = Payment::query()->lockForUpdate()->find($payment->id);

            if ($payment->status->isFinal()) {
                // A later report of the same success may carry the stored card (PayTR sends it
                // only to its webhook, which can arrive after the customer's callback).
                if ($payment->status === PaymentStatus::Succeeded && $result->successful() && $result->savedCard && ! $payment->payment_method_id) {
                    $this->attachSavedCard($payment, $result, $events, late: true);
                    $payment->save();
                }

                return;
            }

            $payment->raw = $result->raw ?: $payment->raw;

            match ($result->status) {
                ChargeStatus::Succeeded => $this->succeeded($payment, $result, $events),
                ChargeStatus::Failed => $this->failed($payment, $result, $events),
                ChargeStatus::RequiresAction => $this->requiresAction($payment, $result, $events),
                ChargeStatus::Unknown, ChargeStatus::Pending => $this->unknown($payment, $result),
            };
        });

        // Dispatch after commit so listeners see consistent data.
        foreach ($events as $event) {
            event($event);
        }

        return $payment->refresh();
    }

    protected function succeeded(Payment $payment, ChargeResult $result, array &$events): void
    {
        $payment->forceFill([
            'status' => PaymentStatus::Succeeded,
            'gateway_payment_id' => $result->gatewayPaymentId ?? $payment->gateway_payment_id,
            'paid_at' => now(),
            'failure_code' => null,
            'failure_message' => null,
            'decline_type' => null,
        ]);

        $this->attachSavedCard($payment, $result, $events);

        $payment->save();
        $events[] = new PaymentSucceeded($payment);

        if ($invoice = $payment->invoice) {
            $this->invoices->markPaid($invoice, $payment);

            if ($subscription = $invoice->subscription) {
                $this->activate($subscription, $payment->paymentMethod, $invoice, $events);
            }
        }
    }

    /**
     * Register the card stored during the payment, and give it to the payment's subscription
     * when it has none yet.
     */
    protected function attachSavedCard(Payment $payment, ChargeResult $result, array &$events, bool $late = false): void
    {
        if (! $result->savedCard || ! $payment->save_card || ! $payment->billable) {
            return;
        }

        $method = $payment->billable->registerPaymentMethod($result->savedCard);
        $payment->payment_method_id = $method->id;

        // On first success activate() links the subscription; after a late report, do it here.
        $subscription = $late ? $payment->invoice?->subscription : null;

        if ($subscription && ! $subscription->payment_method_id) {
            $subscription->forceFill(['payment_method_id' => $method->id])->save();
            $events[] = new SubscriptionUpdated($subscription);
        }
    }

    protected function failed(Payment $payment, ChargeResult $result, array &$events): void
    {
        $payment->forceFill([
            'status' => PaymentStatus::Failed,
            'gateway_payment_id' => $result->gatewayPaymentId ?? $payment->gateway_payment_id,
            'failure_code' => $result->failureCode,
            'failure_message' => $result->failureMessage,
            'decline_type' => $result->declineType,
        ])->save();

        $events[] = new PaymentFailed($payment);

        $this->scheduleRetry($payment, $result->declineType, $events);
    }

    protected function requiresAction(Payment $payment, ChargeResult $result, array &$events): void
    {
        if ($payment->off_session) {
            // An off-session attempt cannot be authenticated: it failed, the customer must pay on-session.
            $payment->forceFill([
                'status' => PaymentStatus::Failed,
                'failure_code' => $result->failureCode ?? 'authentication_required',
                'failure_message' => $result->failureMessage ?? 'The bank requires 3D Secure authentication.',
                'decline_type' => DeclineType::Authentication,
            ])->save();

            $this->scheduleRetry($payment, DeclineType::Authentication, $events);
        } else {
            $payment->forceFill(['status' => PaymentStatus::RequiresAction])->save();
        }

        $events[] = new PaymentActionRequired($payment);
    }

    protected function unknown(Payment $payment, ChargeResult $result): void
    {
        // Leave it "processing"; the reconciler looks it up before anything is retried.
        $payment->forceFill([
            'status' => PaymentStatus::Processing,
            'failure_message' => $result->failureMessage,
        ])->save();
    }

    /**
     * Dunning: schedule the next automatic attempt and move the subscription to past_due.
     */
    protected function scheduleRetry(Payment $payment, ?DeclineType $declineType, array &$events): void
    {
        $invoice = $payment->invoice;

        if (! $invoice || ! $invoice->isOpen()) {
            return;
        }

        $invoice->attempt_count++;

        $firstFailure = $invoice->payments()->where('status', PaymentStatus::Failed)->min('created_at') ?? now();
        $retry = $declineType === DeclineType::Soft
            ? DunningPolicy::nextAttemptAt($invoice->attempt_count, \Illuminate\Support\Carbon::parse($firstFailure))
            : null;

        $invoice->next_payment_attempt_at = $retry;
        $invoice->save();

        $subscription = $invoice->subscription;

        if (! $subscription) {
            return;
        }

        if (in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Trialing], true)) {
            $subscription->forceFill(['status' => SubscriptionStatus::PastDue])->save();
            $events[] = new SubscriptionUpdated($subscription);
        }

        $events[] = new SubscriptionPaymentFailed($subscription, $invoice, $payment, $retry);
    }

    protected function activate(Subscription $subscription, ?PaymentMethod $method, Invoice $invoice, array &$events): void
    {
        $changes = [];

        if (in_array($subscription->status, [
            SubscriptionStatus::Incomplete, SubscriptionStatus::PastDue, SubscriptionStatus::Unpaid,
        ], true) || ($subscription->status === SubscriptionStatus::Trialing && ! $subscription->onTrial())) {
            $changes['status'] = SubscriptionStatus::Active;
            $changes['incomplete_expires_at'] = null;
        }

        if ($method && ! $subscription->payment_method_id) {
            $changes['payment_method_id'] = $method->id;
        }

        if ($changes) {
            $subscription->forceFill($changes)->save();
            $events[] = new SubscriptionUpdated($subscription);
        }

        if ($invoice->billing_reason === 'subscription_cycle') {
            $events[] = new SubscriptionRenewed($subscription, $invoice);
        }
    }
}
