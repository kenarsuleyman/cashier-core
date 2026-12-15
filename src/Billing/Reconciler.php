<?php

namespace CashierCore\Billing;

use CashierCore\Cashier;
use CashierCore\Enums\ChargeStatus;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Events\PaymentReconciliationStalled;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Models\Payment;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Resolves charges whose outcome is unknown (timeouts, 5xx) by looking them up
 * at the gateway with their idempotency key. Nothing is retried before that.
 * Also finds payments the customer completed without the result reaching us.
 */
class Reconciler
{
    /** Minutes before a payment that waits for the customer is looked up the first time. */
    protected const UNFINISHED_AFTER_MINUTES = 10;

    public function __construct(protected PaymentFinalizer $finalizer, protected PaymentProcessor $processor)
    {
    }

    /**
     * @return int number of payments resolved
     */
    public function run(): int
    {
        $resolved = 0;
        $after = Carbon::now()->subMinutes((int) config('cashier.reconcile_after_minutes', 2));

        Payment::query()
            ->where('status', PaymentStatus::Processing)
            ->where('updated_at', '<=', $after)
            ->orderBy('created_at')
            ->each(function (Payment $payment) use (&$resolved) {
                if ($this->reconcile($payment)) {
                    $resolved++;
                }
            });

        return $resolved + $this->settleUnfinished();
    }

    /**
     * Find payments the customer made on the bank's page without the callback or webhook reaching us.
     *
     * @return int number of payments found paid
     */
    public function settleUnfinished(): int
    {
        $settled = 0;
        $now = Carbon::now();

        Payment::query()
            ->where('status', PaymentStatus::RequiresAction)
            ->where('created_at', '>=', $now->copy()->subHours((int) config('cashier.reconcile_unfinished_for_hours', 24)))
            ->where('updated_at', '<=', $now->copy()->subMinutes(self::UNFINISHED_AFTER_MINUTES))
            ->eachById(function (Payment $payment) use (&$settled, $now) {
                // Wait as long again as the payment was old at the last lookup: 10, 20, 40, 80... minutes.
                if ($payment->updated_at->diffInSeconds($now) < $payment->created_at->diffInSeconds($payment->updated_at)) {
                    return;
                }

                // Before the call, so that a gateway that is down is not called on every run.
                $payment->touch();

                try {
                    $settled += (int) $this->processor->settleIfPaid($payment);
                } catch (Throwable $e) {
                    report($e);
                }
            });

        return $settled;
    }

    public function reconcile(Payment $payment): bool
    {
        try {
            $result = Cashier::gateway($payment->gateway)->findPayment(
                PaymentLookup::byIdempotencyKey($payment->idempotency_key, $payment->money()),
            );
        } catch (Throwable $e) {
            report($e);
            $this->stalled($payment);

            return false;
        }

        if ($result && in_array($result->status, [ChargeStatus::Succeeded, ChargeStatus::Failed], true)) {
            $this->finalizer->finalize($payment, $result);

            return true;
        }

        $notFoundAfter = (int) config('cashier.reconcile_not_found_after_minutes', 15);

        if ($result === null && $payment->created_at->lte(Carbon::now()->subMinutes($notFoundAfter))) {
            // The gateway never saw it: safe to fail and retry later with a new key.
            $this->finalizer->finalize($payment, ChargeResult::failed(
                $payment->idempotency_key, 'no_record', 'The gateway has no record of this payment.', DeclineType::Soft,
            ));

            return true;
        }

        $this->stalled($payment);

        return false;
    }

    protected function stalled(Payment $payment): void
    {
        if ($payment->created_at->lte(Carbon::now()->subHour())) {
            PaymentReconciliationStalled::dispatch($payment);
        }
    }
}
