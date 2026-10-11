<?php

namespace CashierCore\Models\Concerns;

use CashierCore\Cashier;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Exceptions\SubscriptionUpdateFailure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Status checks and query scopes.
 *
 * @mixin \CashierCore\Models\Subscription
 */
trait ManagesSubscriptionStatus
{
    /**
     * Active, on trial or within the grace period.
     */
    public function valid(): bool
    {
        return $this->active() || $this->onTrial() || $this->onGracePeriod();
    }

    public function active(): bool
    {
        return ! $this->ended()
            && $this->status !== SubscriptionStatus::Paused
            && $this->status !== SubscriptionStatus::IncompleteExpired
            && $this->status !== SubscriptionStatus::Unpaid
            && (! Cashier::$deactivateIncomplete || $this->status !== SubscriptionStatus::Incomplete)
            && (! Cashier::$deactivatePastDue || $this->status !== SubscriptionStatus::PastDue);
    }

    public function scopeActive(Builder $query): void
    {
        $exclude = [SubscriptionStatus::Paused, SubscriptionStatus::IncompleteExpired, SubscriptionStatus::Unpaid, SubscriptionStatus::Canceled];

        if (Cashier::$deactivateIncomplete) {
            $exclude[] = SubscriptionStatus::Incomplete;
        }

        if (Cashier::$deactivatePastDue) {
            $exclude[] = SubscriptionStatus::PastDue;
        }

        $query->whereNotIn('status', $exclude)->where(function ($query) {
            $query->whereNull('ends_at')->orWhere('ends_at', '>', Carbon::now());
        });
    }

    public function incomplete(): bool
    {
        return $this->status === SubscriptionStatus::Incomplete;
    }

    public function scopeIncomplete(Builder $query): void
    {
        $query->where('status', SubscriptionStatus::Incomplete);
    }

    public function pastDue(): bool
    {
        return $this->status === SubscriptionStatus::PastDue;
    }

    public function scopePastDue(Builder $query): void
    {
        $query->where('status', SubscriptionStatus::PastDue);
    }

    public function unpaid(): bool
    {
        return $this->status === SubscriptionStatus::Unpaid;
    }

    public function paused(): bool
    {
        return $this->status === SubscriptionStatus::Paused;
    }

    public function scopePaused(Builder $query): void
    {
        $query->where('status', SubscriptionStatus::Paused);
    }

    /**
     * Whether the latest payment of this subscription did not succeed.
     */
    public function hasIncompletePayment(): bool
    {
        return $this->incomplete() || $this->pastDue() || $this->unpaid();
    }

    public function recurring(): bool
    {
        return ! $this->onTrial() && ! $this->canceled();
    }

    public function scopeRecurring(Builder $query): void
    {
        $query->notOnTrial()->notCanceled();
    }

    public function canceled(): bool
    {
        return ! is_null($this->ends_at) || $this->status === SubscriptionStatus::Canceled;
    }

    public function scopeCanceled(Builder $query): void
    {
        $query->whereNotNull('ends_at');
    }

    public function scopeNotCanceled(Builder $query): void
    {
        $query->whereNull('ends_at');
    }

    public function ended(): bool
    {
        return $this->canceled() && ! $this->onGracePeriod();
    }

    public function scopeEnded(Builder $query): void
    {
        $query->whereNotNull('ends_at')->where('ends_at', '<=', Carbon::now());
    }

    public function onTrial(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isFuture();
    }

    public function scopeOnTrial(Builder $query): void
    {
        $query->whereNotNull('trial_ends_at')->where('trial_ends_at', '>', Carbon::now());
    }

    public function scopeNotOnTrial(Builder $query): void
    {
        $query->where(fn ($query) => $query->whereNull('trial_ends_at')->orWhere('trial_ends_at', '<=', Carbon::now()));
    }

    public function hasExpiredTrial(): bool
    {
        return $this->trial_ends_at && $this->trial_ends_at->isPast();
    }

    public function onGracePeriod(): bool
    {
        return $this->ends_at && $this->ends_at->isFuture() && $this->status !== SubscriptionStatus::Canceled;
    }

    public function scopeOnGracePeriod(Builder $query): void
    {
        $query->whereNotNull('ends_at')->where('ends_at', '>', Carbon::now());
    }

    public function currentPeriodStart(): ?Carbon
    {
        return $this->current_period_start;
    }

    public function currentPeriodEnd(): ?Carbon
    {
        return $this->current_period_end;
    }

    protected function guardAgainstIncomplete(): void
    {
        if ($this->incomplete() || $this->status === SubscriptionStatus::IncompleteExpired) {
            throw SubscriptionUpdateFailure::incompleteSubscription($this);
        }

        if ($this->ended()) {
            throw SubscriptionUpdateFailure::ended($this);
        }
    }
}
