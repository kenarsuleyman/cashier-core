<?php

namespace CashierCore\Models\Concerns;

use Carbon\CarbonInterface;
use CashierCore\Billing\InvoiceBuilder;
use CashierCore\Cashier;
use CashierCore\Enums\InvoiceStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Events\SubscriptionCanceled;
use CashierCore\Events\SubscriptionUpdated;
use CashierCore\Exceptions\SubscriptionUpdateFailure;
use CashierCore\Models\Invoice;
use CashierCore\Models\InvoiceLine;
use Illuminate\Support\Carbon;

/**
 * Cancelling (now or at period end) and resuming.
 *
 * @mixin \CashierCore\Models\Subscription
 */
trait ManagesSubscriptionCancellation
{
    /**
     * Cancel at the end of the current period (or trial). The subscription stays valid until then.
     */
    public function cancel(): static
    {
        return $this->cancelAt($this->onTrial() ? $this->trial_ends_at : ($this->current_period_end ?? Carbon::now()));
    }

    public function cancelAt(CarbonInterface $date): static
    {
        if ($date->lte(Carbon::now())) {
            return $this->cancelNow();
        }

        $this->forceFill(['ends_at' => Cashier::normalizeDate($date)])->save();

        SubscriptionUpdated::dispatch($this);

        return $this;
    }

    /**
     * Cancel immediately. Open invoices of the subscription are voided.
     */
    public function cancelNow(): static
    {
        $this->forceFill([
            'status' => SubscriptionStatus::Canceled,
            'ends_at' => Carbon::now(),
        ])->save();

        $this->invoices()->whereIn('status', [InvoiceStatus::Open, InvoiceStatus::Draft])->get()
            ->each(fn (Invoice $invoice) => app(InvoiceBuilder::class)->void($invoice));

        SubscriptionCanceled::dispatch($this);

        return $this;
    }

    /**
     * Cancel immediately and invoice pending lines (e.g. prorations) right away.
     */
    public function cancelNowAndInvoice(): static
    {
        if (InvoiceLine::query()->pending()->where('subscription_id', $this->id)->exists()) {
            $this->invoiceNow(newCycle: false);
        }

        return $this->cancelNow();
    }

    /**
     * Undo cancel() while on the grace period.
     */
    public function resume(): static
    {
        if (! $this->onGracePeriod()) {
            throw SubscriptionUpdateFailure::cannotResume($this);
        }

        $this->forceFill(['ends_at' => null])->save();

        SubscriptionUpdated::dispatch($this);

        return $this;
    }
}
