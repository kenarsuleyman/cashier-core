<?php

namespace CashierCore\Models;

use CashierCore\Cashier;
use CashierCore\Concerns\Prorates;
use CashierCore\Enums\Interval;
use CashierCore\Enums\InvoiceStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Models\Concerns\ManagesSubscriptionCancellation;
use CashierCore\Models\Concerns\ManagesSubscriptionItems;
use CashierCore\Models\Concerns\ManagesSubscriptionPausing;
use CashierCore\Models\Concerns\ManagesSubscriptionPayments;
use CashierCore\Models\Concerns\ManagesSubscriptionStatus;
use CashierCore\Models\Concerns\ManagesSubscriptionTrials;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A subscription billed by the cashier-core engine.
 *
 * @property int $id
 * @property string $type
 * @property SubscriptionStatus $status
 * @property string $gateway
 * @property string $currency
 * @property Interval $interval
 * @property int $interval_count
 * @property Carbon|null $billing_cycle_anchor
 * @property Carbon|null $current_period_start
 * @property Carbon|null $current_period_end
 * @property Carbon|null $trial_ends_at
 * @property Carbon|null $ends_at
 * @property Carbon|null $paused_at
 * @property Carbon|null $resumes_at
 * @property Carbon|null $incomplete_expires_at
 * @property \Illuminate\Database\Eloquent\Collection<int, SubscriptionItem> $items
 */
class Subscription extends Model
{
    use ManagesSubscriptionCancellation;
    use ManagesSubscriptionItems;
    use ManagesSubscriptionPausing;
    use ManagesSubscriptionPayments;
    use ManagesSubscriptionStatus;
    use ManagesSubscriptionTrials;
    use Prorates;

    protected $guarded = [];

    protected $with = ['items'];

    protected $casts = [
        'status' => SubscriptionStatus::class,
        'interval' => Interval::class,
        'interval_count' => 'integer',
        'billing_cycle_anchor' => 'datetime',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'trial_ends_at' => 'datetime',
        'ends_at' => 'datetime',
        'paused_at' => 'datetime',
        'resumes_at' => 'datetime',
        'incomplete_expires_at' => 'datetime',
        'metadata' => 'array',
    ];

    // ---------------------------------------------------------------- relations

    public function billable()
    {
        return $this->morphTo();
    }

    public function owner()
    {
        return $this->billable();
    }

    public function user()
    {
        return $this->billable();
    }

    public function items()
    {
        return $this->hasMany(Cashier::$subscriptionItemModel);
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class)->orderByDesc('id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class)->orderByDesc('created_at');
    }

    public function latestInvoice(): ?Invoice
    {
        return $this->invoices()->whereIn('status', [InvoiceStatus::Open, InvoiceStatus::Paid])->first();
    }

    public function latestPayment(): ?Payment
    {
        return $this->payments()->first();
    }
}
