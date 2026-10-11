<?php

namespace CashierCore\Models\Concerns;

use Carbon\CarbonInterface;
use CashierCore\Billing\PeriodCalculator;
use CashierCore\Cashier;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Events\SubscriptionPaused;
use CashierCore\Events\SubscriptionResumed;
use CashierCore\Exceptions\SubscriptionUpdateFailure;
use Illuminate\Support\Carbon;

/**
 * Pausing and unpausing collection.
 *
 * @mixin \CashierCore\Models\Subscription
 */
trait ManagesSubscriptionPausing
{
    /**
     * Pause billing now. Optionally resume automatically at a date.
     */
    public function pause(?CarbonInterface $resumesAt = null): static
    {
        $this->forceFill([
            'status' => SubscriptionStatus::Paused,
            'paused_at' => Carbon::now(),
            'resumes_at' => $resumesAt ? Cashier::normalizeDate($resumesAt) : null,
        ])->save();

        SubscriptionPaused::dispatch($this);

        return $this;
    }

    public function pauseUntil(CarbonInterface $date): static
    {
        return $this->pause($date);
    }

    /**
     * Resume a paused subscription. If its period ended while paused, a new period starts now and is invoiced.
     */
    public function unpause(): static
    {
        if (! $this->paused()) {
            throw SubscriptionUpdateFailure::notPaused($this);
        }

        $now = Carbon::now();
        $newCycle = $this->current_period_end === null || $this->current_period_end->lte($now);

        $this->forceFill(array_filter([
            'status' => SubscriptionStatus::Active,
            'paused_at' => null,
            'resumes_at' => null,
            'billing_cycle_anchor' => $newCycle ? $now : null,
            'current_period_start' => $newCycle ? $now : null,
            'current_period_end' => $newCycle ? PeriodCalculator::boundary($now, $this->interval, $this->interval_count, 1) : null,
        ], fn ($value) => $value !== null) + ['paused_at' => null, 'resumes_at' => null])->save();

        SubscriptionResumed::dispatch($this);

        if ($newCycle) {
            $this->invoiceNow(newCycle: true);
        }

        return $this;
    }
}
