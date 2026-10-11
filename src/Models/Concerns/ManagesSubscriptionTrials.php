<?php

namespace CashierCore\Models\Concerns;

use Carbon\CarbonInterface;
use CashierCore\Billing\PeriodCalculator;
use CashierCore\Cashier;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Events\SubscriptionUpdated;
use Illuminate\Support\Carbon;

/**
 * Ending, skipping and extending trials.
 *
 * @mixin \CashierCore\Models\Subscription
 */
trait ManagesSubscriptionTrials
{
    /**
     * End the trial now and start billing.
     */
    public function endTrial(): static
    {
        if (! $this->onTrial()) {
            return $this;
        }

        $now = Carbon::now();

        $this->forceFill([
            'trial_ends_at' => $now,
            'billing_cycle_anchor' => $now,
            'current_period_start' => $now,
            'current_period_end' => PeriodCalculator::boundary($now, $this->interval, $this->interval_count, 1),
        ])->save();

        $this->invoiceNow(newCycle: true);

        return $this;
    }

    public function skipTrial(): static
    {
        return $this->endTrial();
    }

    /**
     * Extend (or shorten) the trial to the given date.
     */
    public function extendTrial(CarbonInterface $date): static
    {
        if ($date->isPast()) {
            throw new \InvalidArgumentException('The trial can only be extended to a future date.');
        }

        $date = Cashier::normalizeDate($date);

        $this->forceFill([
            'status' => SubscriptionStatus::Trialing,
            'trial_ends_at' => $date,
            'billing_cycle_anchor' => $date,
            'current_period_end' => $date,
        ])->save();

        SubscriptionUpdated::dispatch($this);

        return $this;
    }
}
