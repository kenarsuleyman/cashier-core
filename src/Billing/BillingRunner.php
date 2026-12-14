<?php

namespace CashierCore\Billing;

use CashierCore\Cashier;
use CashierCore\Enums\InvoiceStatus;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Events\SubscriptionCanceled;
use CashierCore\Events\SubscriptionUpdated;
use CashierCore\Models\Invoice;
use CashierCore\Models\Subscription;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The billing run (cashier:bill). Safe to run concurrently and repeatedly:
 * periods are advanced under a row lock, invoices are unique per period and
 * charges are write-ahead logged.
 */
class BillingRunner
{
    public function __construct(
        protected InvoiceBuilder $invoices,
        protected PaymentProcessor $payments,
        protected Reconciler $reconciler,
        protected RefundSettler $refunds,
    ) {
    }

    /**
     * @return array{advanced: int, collected: int, reconciled: int, refunds_settled: int, expired: int, resumed: int, finalized: int, errors: int}
     */
    public function run(): array
    {
        $stats = ['advanced' => 0, 'collected' => 0, 'reconciled' => 0, 'refunds_settled' => 0, 'expired' => 0, 'resumed' => 0, 'finalized' => 0, 'errors' => 0];

        $stats['reconciled'] = $this->reconciler->run();
        $stats['refunds_settled'] = $this->refunds->reconcile();
        $this->housekeeping($stats);
        $this->advance($stats);
        $this->collect($stats);

        return $stats;
    }

    /**
     * Phase A: start new periods (renewals, trial ends, scheduled cancellations).
     */
    public function advance(array &$stats): void
    {
        $model = Cashier::$subscriptionModel;

        $model::query()
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trialing, SubscriptionStatus::PastDue])
            ->whereNotNull('current_period_end')
            ->where('current_period_end', '<=', Carbon::now())
            ->orderBy('id')
            ->chunkById(100, function ($subscriptions) use (&$stats) {
                foreach ($subscriptions as $subscription) {
                    try {
                        if ($this->advanceSubscription($subscription)) {
                            $stats['advanced']++;
                        }
                    } catch (Throwable $e) {
                        $stats['errors']++;
                        report($e);
                    }
                }
            });
    }

    public function advanceSubscription(Subscription $subscription): bool
    {
        $events = [];

        $advanced = DB::transaction(function () use ($subscription, &$events) {
            $subscription = $subscription::query()->lockForUpdate()->find($subscription->id);

            if (! $subscription->current_period_end || $subscription->current_period_end->isFuture()) {
                return false;
            }

            if ($subscription->ends_at && $subscription->ends_at->lte($subscription->current_period_end)) {
                $subscription->forceFill(['status' => SubscriptionStatus::Canceled])->save();
                $events[] = new SubscriptionCanceled($subscription);

                return true;
            }

            if ($subscription->status === SubscriptionStatus::Trialing && ! $subscription->chargeablePaymentMethod()) {
                return $this->trialEndedWithoutCard($subscription, $events);
            }

            $start = $subscription->current_period_end;
            $end = PeriodCalculator::nextBoundary(
                $subscription->billing_cycle_anchor ?? $start, $subscription->interval, $subscription->interval_count, $start,
            );

            $subscription->forceFill(['current_period_start' => $start, 'current_period_end' => $end])->save();

            try {
                $this->invoices->forSubscription($subscription, 'subscription_cycle', 's:'.$subscription->id.':cycle:'.$start->getTimestamp(), $start, $end);
            } catch (UniqueConstraintViolationException) {
                // Another run already invoiced this period.
            }

            return true;
        });

        foreach ($events as $event) {
            event($event);
        }

        return $advanced;
    }

    /**
     * Phase B: charge open invoices that are due.
     */
    public function collect(array &$stats): void
    {
        Invoice::query()
            ->where('status', InvoiceStatus::Open)
            ->where('auto_collect', true)
            ->where('amount_due', '>', 0)
            ->whereNotNull('next_payment_attempt_at')
            ->where('next_payment_attempt_at', '<=', Carbon::now())
            ->whereDoesntHave('payments', fn ($query) => $query->whereIn('status', [PaymentStatus::Processing, PaymentStatus::Pending]))
            ->where(fn ($query) => $query->whereNull('subscription_id')->orWhereHas('subscription', fn ($query) => $query->where('status', '!=', SubscriptionStatus::Incomplete)))
            ->orderBy('id')
            ->chunkById(100, function ($invoices) use (&$stats) {
                foreach ($invoices as $invoice) {
                    try {
                        $this->payments->collectInvoice($invoice);
                        $stats['collected']++;
                    } catch (Throwable $e) {
                        $stats['errors']++;
                        report($e);
                    }
                }
            });
    }

    /**
     * Phase D: expire incomplete subscriptions, resume paused ones, apply the dunning final action.
     */
    public function housekeeping(array &$stats): void
    {
        $model = Cashier::$subscriptionModel;

        $model::query()
            ->where('status', SubscriptionStatus::Incomplete)
            ->whereNotNull('incomplete_expires_at')
            ->where('incomplete_expires_at', '<=', Carbon::now())
            ->each(function (Subscription $subscription) use (&$stats) {
                $subscription->forceFill(['status' => SubscriptionStatus::IncompleteExpired])->save();
                $subscription->invoices()->open()->get()->each(fn (Invoice $invoice) => $this->invoices->void($invoice));
                $subscription->payments()->where('status', PaymentStatus::RequiresAction)->update(['status' => PaymentStatus::Canceled]);
                SubscriptionUpdated::dispatch($subscription);
                $stats['expired']++;
            });

        $model::query()
            ->where('status', SubscriptionStatus::Paused)
            ->whereNotNull('resumes_at')
            ->where('resumes_at', '<=', Carbon::now())
            ->each(function (Subscription $subscription) use (&$stats) {
                try {
                    $subscription->unpause();
                } catch (Throwable $e) {
                    report($e);
                }

                $stats['resumed']++;
            });

        // Dunning final action once the retry window is over.
        $model::query()
            ->where('status', SubscriptionStatus::PastDue)
            ->each(function (Subscription $subscription) use (&$stats) {
                $invoice = $subscription->invoices()->open()->where('amount_due', '>', 0)->first();
                $firstFailure = $invoice?->payments()->where('status', PaymentStatus::Failed)->min('created_at');

                // Wait while a retry is scheduled, and give the customer until the deadline to fix their card.
                if (! $invoice || ! $firstFailure || $invoice->next_payment_attempt_at !== null
                    || DunningPolicy::deadline(Carbon::parse($firstFailure))->isFuture()) {
                    return;
                }

                $this->applyFinalAction($subscription, $invoice);
                $stats['finalized']++;
            });
    }

    protected function applyFinalAction(Subscription $subscription, Invoice $invoice): void
    {
        match (DunningPolicy::finalAction()) {
            'unpaid' => $subscription->forceFill(['status' => SubscriptionStatus::Unpaid])->save(),
            'pause' => $subscription->pause(),
            default => (function () use ($subscription, $invoice) {
                $this->invoices->void($invoice, InvoiceStatus::Uncollectible);
                $subscription->cancelNow();
            })(),
        };

        if (DunningPolicy::finalAction() !== 'cancel') {
            SubscriptionUpdated::dispatch($subscription);
        }
    }

    protected function trialEndedWithoutCard(Subscription $subscription, array &$events): bool
    {
        match (config('cashier.trial_end_without_payment_method', 'cancel')) {
            'pause' => $subscription->forceFill(['status' => SubscriptionStatus::Paused, 'paused_at' => Carbon::now()])->save(),
            'past_due' => $subscription->forceFill(['status' => SubscriptionStatus::PastDue])->save(),
            default => $subscription->forceFill(['status' => SubscriptionStatus::Canceled, 'ends_at' => $subscription->current_period_end])->save(),
        };

        $events[] = $subscription->status === SubscriptionStatus::Canceled
            ? new SubscriptionCanceled($subscription)
            : new SubscriptionUpdated($subscription);

        return true;
    }
}
