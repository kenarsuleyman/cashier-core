<?php

namespace CashierCore\Models;

use CashierCore\Cashier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A coupon applied to a customer (all invoices) or to one subscription.
 *
 * @property int|null $remaining_cycles
 * @property Carbon|null $ends_at
 */
class Discount extends Model
{
    protected $table = 'cashier_discounts';

    protected $guarded = [];

    protected $with = ['coupon'];

    protected $casts = [
        'ends_at' => 'datetime',
    ];

    public function coupon()
    {
        return $this->belongsTo(Coupon::class);
    }

    public function billable()
    {
        return $this->morphTo();
    }

    public function subscription()
    {
        return $this->belongsTo(Cashier::$subscriptionModel);
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNull('ends_at')->where(fn ($query) => $query->whereNull('remaining_cycles')->orWhere('remaining_cycles', '>', 0));
    }

    public function isActive(): bool
    {
        return $this->ends_at === null && ($this->remaining_cycles === null || $this->remaining_cycles > 0);
    }

    /**
     * Count one invoice against the discount's duration.
     */
    public function consume(): void
    {
        if ($this->coupon->duration === 'forever') {
            return;
        }

        $remaining = $this->coupon->duration === 'once' ? 0 : max(0, ($this->remaining_cycles ?? 1) - 1);

        $this->forceFill([
            'remaining_cycles' => $remaining,
            'ends_at' => $remaining === 0 ? Carbon::now() : null,
        ])->save();
    }
}
