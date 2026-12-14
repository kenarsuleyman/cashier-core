<?php

namespace CashierCore\Billing;

use CashierCore\Cashier;
use CashierCore\Contracts\ReconcilesRefunds;
use CashierCore\Enums\WebhookType;
use CashierCore\Events\PaymentRefunded;
use CashierCore\Events\RefundFailed;
use CashierCore\Events\RefundReconciliationStalled;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\RefundLookup;
use CashierCore\Gateway\Data\RefundResult;
use CashierCore\Gateway\Data\WebhookEvent;
use CashierCore\Models\Payment;
use CashierCore\Models\Refund;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Applies a gateway's refund outcome to a refund row. Idempotent: a refund
 * leaves "pending" once, and only a succeeded refund adds to the payment's
 * refunded_amount.
 *
 * Gateways that settle refunds later answer RefundResult::pending(); such a
 * refund is settled by a webhook (WebhookType::Refunded / RefundFailed) or by
 * the reconciler, through Contracts\ReconcilesRefunds.
 */
class RefundSettler
{
    public function settle(Refund $refund, RefundResult $result): Refund
    {
        if ($result->pending) {
            $refund->forceFill([
                'gateway_refund_id' => $refund->gateway_refund_id ?? $result->gatewayRefundId,
                'raw' => $result->raw,
            ])->save();

            return $refund;
        }

        $settled = DB::transaction(function () use ($refund, $result) {
            $refund = Refund::query()->lockForUpdate()->find($refund->id);

            if (! $refund->isPending()) {
                return null;
            }

            $refund->forceFill([
                'status' => $result->succeeded ? 'succeeded' : 'failed',
                'gateway_refund_id' => $result->gatewayRefundId ?? $refund->gateway_refund_id,
                'failure_message' => $result->succeeded ? null : ($result->failureMessage ?? $result->failureCode),
                'raw' => $result->raw ?: $refund->raw,
            ])->save();

            if ($result->succeeded) {
                Payment::query()->whereKey($refund->payment_id)->increment('refunded_amount', $refund->amount);
            }

            return $refund;
        });

        if (! $settled) {
            return $refund->refresh();
        }

        $payment = $settled->payment()->first();

        $settled->isSucceeded()
            ? PaymentRefunded::dispatch($payment, $settled)
            : RefundFailed::dispatch($payment, $settled);

        return $settled;
    }

    /**
     * Settle the refund a webhook reports. It matches a pending refund by the
     * gateway's refund id, else by amount, else the oldest pending one.
     * A refund made outside Cashier is recorded only when the event carries
     * a refund id (otherwise a redelivered webhook would count it twice).
     */
    public function fromWebhook(Payment $payment, WebhookEvent $event): ?Refund
    {
        $refund = $this->matchPending($payment, $event);
        $amount = $event->amount ?? ($refund ? new Money($refund->amount, $refund->currency) : null);

        if ($refund) {
            return $this->settle($refund, $event->type === WebhookType::Refunded
                ? RefundResult::succeeded($amount, $event->gatewayRefundId, $event->raw)
                : RefundResult::failed($amount, 'webhook_failure', null, $event->gatewayRefundId, $event->raw));
        }

        if ($event->type !== WebhookType::Refunded || ! $event->gatewayRefundId || ! $amount) {
            return null;
        }

        return $this->recordExternal($payment, $amount, $event);
    }

    /**
     * Look pending refunds up at gateways that support it.
     *
     * @return int number of refunds settled
     */
    public function reconcile(): int
    {
        $settled = 0;
        $after = Carbon::now()->subMinutes((int) config('cashier.reconcile_after_minutes', 2));

        Refund::query()
            ->where('status', 'pending')
            ->where('updated_at', '<=', $after)
            ->with('payment')
            ->orderBy('created_at')
            ->orderBy('id')
            ->each(function (Refund $refund) use (&$settled) {
                if ($this->reconcileOne($refund)) {
                    $settled++;
                }
            });

        return $settled;
    }

    public function reconcileOne(Refund $refund): bool
    {
        $payment = $refund->payment;
        $gateway = Cashier::gateway($payment->gateway);

        if (! $gateway instanceof ReconcilesRefunds) {
            $this->stalled($refund);

            return false;
        }

        try {
            $result = $gateway->findRefund(new RefundLookup(
                gatewayPaymentId: (string) $payment->gateway_payment_id,
                paymentIdempotencyKey: $payment->idempotency_key,
                amount: new Money($refund->amount, $refund->currency),
                idempotencyKey: $refund->idempotency_key,
                gatewayRefundId: $refund->gateway_refund_id,
                settledAmount: new Money((int) $payment->fresh()->refunded_amount, $payment->currency),
            ));
        } catch (Throwable $e) {
            report($e);
            $this->stalled($refund);

            return false;
        }

        $notFoundAfter = (int) config('cashier.reconcile_not_found_after_minutes', 15);

        if ($result === null && $refund->created_at->lte(Carbon::now()->subMinutes($notFoundAfter))) {
            // The gateway never saw it: nothing was refunded.
            $result = RefundResult::failed(new Money($refund->amount, $refund->currency), 'no_record', 'The gateway has no record of this refund.');
        }

        if ($result === null || $result->pending) {
            $this->stalled($refund);

            return false;
        }

        $this->settle($refund, $result);

        return true;
    }

    protected function matchPending(Payment $payment, WebhookEvent $event): ?Refund
    {
        $pending = $payment->refunds()->where('status', 'pending')->orderBy('created_at')->orderBy('id');

        if ($event->gatewayRefundId) {
            $match = (clone $pending)->where('gateway_refund_id', $event->gatewayRefundId)->first();

            if ($match) {
                return $match;
            }
        }

        if ($event->amount) {
            return (clone $pending)->where('amount', $event->amount->amount)->first();
        }

        return $pending->first();
    }

    protected function recordExternal(Payment $payment, Money $amount, WebhookEvent $event): ?Refund
    {
        $refund = DB::transaction(function () use ($payment, $amount, $event) {
            $payment = Payment::query()->lockForUpdate()->find($payment->id);

            if (Refund::query()->where('payment_id', $payment->id)->where('gateway_refund_id', $event->gatewayRefundId)->exists()
                || $amount->amount <= 0
                || $amount->amount > $payment->refundableAmount()) {
                return null;
            }

            $refund = $payment->refunds()->create([
                'amount' => $amount->amount,
                'currency' => $payment->currency,
                'idempotency_key' => Cashier::newIdempotencyKey('rf'),
                'gateway_refund_id' => $event->gatewayRefundId,
                'status' => 'succeeded',
                'reason' => 'external',
                'raw' => $event->raw,
            ]);

            $payment->increment('refunded_amount', $amount->amount);

            return $refund;
        });

        if ($refund) {
            PaymentRefunded::dispatch($payment->fresh(), $refund);
        }

        return $refund;
    }

    protected function stalled(Refund $refund): void
    {
        if ($refund->created_at->lte(Carbon::now()->subDay())) {
            RefundReconciliationStalled::dispatch($refund);
        }
    }
}
