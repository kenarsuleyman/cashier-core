<?php

namespace CashierCore\Models;

use Carbon\CarbonInterface;
use CashierCore\Billing\Coupons;
use CashierCore\Billing\InvoiceBuilder;
use CashierCore\Billing\PaymentProcessor;
use CashierCore\Billing\PeriodCalculator;
use CashierCore\Billing\ProrationCalculator;
use CashierCore\Cashier;
use CashierCore\Concerns\Prorates;
use CashierCore\Enums\Interval;
use CashierCore\Enums\InvoiceStatus;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Enums\ProrationBehavior;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Events\SubscriptionCanceled;
use CashierCore\Events\SubscriptionPaused;
use CashierCore\Events\SubscriptionResumed;
use CashierCore\Events\SubscriptionUpdated;
use CashierCore\Exceptions\SubscriptionUpdateFailure;
use CashierCore\Prices\Price;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

    // ------------------------------------------------------------------- prices

    public function hasPrice(string $price): bool
    {
        return $this->items->contains('price', $price);
    }

    public function hasProduct(string $product): bool
    {
        return $this->items->contains('product', $product);
    }

    public function hasSinglePrice(): bool
    {
        return $this->items->count() === 1;
    }

    public function hasMultiplePrices(): bool
    {
        return $this->items->count() > 1;
    }

    public function findItemOrFail(string $price): SubscriptionItem
    {
        return $this->items()->where('price', $price)->firstOrFail();
    }

    /**
     * The quantity of a single-price subscription.
     */
    public function quantity(): int
    {
        return (int) $this->items->sum('quantity');
    }

    // ------------------------------------------------------------------ status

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

    // ---------------------------------------------------------------- quantity

    public function incrementQuantity(int $count = 1, ?string $price = null): static
    {
        $item = $this->singleItem($price);

        return $this->updateQuantity($item->quantity + $count, $item->price);
    }

    public function incrementAndInvoice(int $count = 1, ?string $price = null): static
    {
        return $this->alwaysInvoice()->incrementQuantity($count, $price);
    }

    public function decrementQuantity(int $count = 1, ?string $price = null): static
    {
        $item = $this->singleItem($price);

        return $this->updateQuantity(max(1, $item->quantity - $count), $item->price);
    }

    public function updateQuantity(int $quantity, ?string $price = null): static
    {
        $item = $this->singleItem($price);

        $prices = $this->currentQuantities();
        $prices[$item->price] = $quantity;

        return $this->changeItems($prices);
    }

    // -------------------------------------------------------------------- swap

    /**
     * Replace the subscription's prices.
     *
     * @param  string|array<int|string, string|int>  $prices  "price", ["a", "b"] or ["a" => quantity]
     */
    public function swap(string|array $prices, array $options = []): static
    {
        $current = $this->currentQuantities();
        $new = [];

        foreach ((array) $prices as $key => $value) {
            [$price, $quantity] = is_int($key) ? [$value, null] : [$key, $value];
            $new[$price] = $quantity ?? ($options['quantity'] ?? ($current[$price] ?? ($this->hasSinglePrice() ? $this->quantity() : 1)));
        }

        return $this->changeItems($new);
    }

    public function swapAndInvoice(string|array $prices, array $options = []): static
    {
        return $this->alwaysInvoice()->swap($prices, $options);
    }

    public function addPrice(string $price, int $quantity = 1): static
    {
        if ($this->hasPrice($price)) {
            throw SubscriptionUpdateFailure::duplicatePrice($this, $price);
        }

        return $this->changeItems($this->currentQuantities() + [$price => $quantity]);
    }

    public function addPriceAndInvoice(string $price, int $quantity = 1): static
    {
        return $this->alwaysInvoice()->addPrice($price, $quantity);
    }

    public function removePrice(string $price): static
    {
        if ($this->hasSinglePrice()) {
            throw SubscriptionUpdateFailure::cannotDeleteLastPrice($this);
        }

        $prices = $this->currentQuantities();
        unset($prices[$price]);

        return $this->changeItems($prices);
    }

    /**
     * Apply new prices/quantities with proration (the core of swap and quantity changes).
     *
     * @param  array<string, int>  $newQuantities
     */
    protected function changeItems(array $newQuantities): static
    {
        $this->guardAgainstIncomplete();

        $behavior = $this->prorationBehavior();
        $this->resetProrationBehavior();

        $prices = collect($newQuantities)->map(fn ($quantity, $id) => Cashier::findPrice($id));
        $this->assertCompatible($prices);

        /** @var Price $first */
        $first = $prices->first();
        $intervalChanged = $first->interval !== $this->interval || $first->intervalCount !== $this->interval_count;

        $invoiceNow = false;

        DB::transaction(function () use ($newQuantities, $prices, $first, $intervalChanged, $behavior, &$invoiceNow) {
            $subscription = static::query()->lockForUpdate()->find($this->id);
            $now = Carbon::now();
            $onTrial = $subscription->onTrial();
            $old = $subscription->items->keyBy('price');

            if (! $onTrial && $behavior !== ProrationBehavior::None && $subscription->current_period_end?->gt($now)) {
                $this->createProrationLines($subscription, $old, $newQuantities, $prices, $now, creditOnly: $intervalChanged);
            }

            if ($intervalChanged && ! $onTrial) {
                // A new interval starts a new billing cycle now and is invoiced immediately.
                $subscription->forceFill([
                    'interval' => $first->interval,
                    'interval_count' => $first->intervalCount,
                    'billing_cycle_anchor' => $now,
                    'current_period_start' => $now,
                    'current_period_end' => PeriodCalculator::boundary($now, $first->interval, $first->intervalCount, 1),
                ])->save();

                $invoiceNow = 'cycle';
            } elseif ($intervalChanged) {
                $subscription->forceFill(['interval' => $first->interval, 'interval_count' => $first->intervalCount])->save();
            } elseif ($behavior === ProrationBehavior::AlwaysInvoice) {
                $invoiceNow = 'update';
            }

            $this->syncItems($subscription, $newQuantities, $prices);
        });

        $this->refresh();

        if ($invoiceNow) {
            $this->invoiceNow($invoiceNow === 'cycle');
        }

        SubscriptionUpdated::dispatch($this);

        return $this;
    }

    /**
     * Pending proration lines: credit unused time on removed/changed items, charge remaining time on new ones.
     */
    protected function createProrationLines(self $subscription, Collection $old, array $newQuantities, Collection $prices, Carbon $now, bool $creditOnly): void
    {
        $start = $subscription->current_period_start;
        $end = $subscription->current_period_end;
        $date = $now->copy()->setTimezone(Cashier::timezone())->format('d.m.Y');

        $line = fn (string $description, ?string $price, int $quantity, int $unit, int $amount) => InvoiceLine::create([
            'billable_type' => $subscription->billable_type,
            'billable_id' => $subscription->billable_id,
            'subscription_id' => $subscription->id,
            'price' => $price,
            'description' => $description,
            'quantity' => $quantity,
            'unit_amount' => $unit,
            'amount' => $amount,
            'currency' => $subscription->currency,
            'proration' => true,
            'period_start' => $now,
            'period_end' => $end,
        ]);

        foreach ($old as $priceId => $item) {
            $unchanged = ! $creditOnly
                && isset($newQuantities[$priceId])
                && $newQuantities[$priceId] === $item->quantity
                && $prices[$priceId]->amount === $item->unit_amount;

            if ($unchanged) {
                continue;
            }

            $credit = ProrationCalculator::prorate(-$item->unit_amount * $item->quantity, $start, $end, $now);

            if ($credit !== 0) {
                $name = Cashier::findPrice($priceId)->name;
                $line(__('Unused time on :qty × :name after :date', ['qty' => $item->quantity, 'name' => $name, 'date' => $date]), $priceId, $item->quantity, $item->unit_amount, $credit);
            }
        }

        if ($creditOnly) {
            return;
        }

        foreach ($newQuantities as $priceId => $quantity) {
            $existing = $old->get($priceId);
            $price = $prices[$priceId];

            if ($existing && $existing->quantity === $quantity && $existing->unit_amount === $price->amount) {
                continue;
            }

            $charge = ProrationCalculator::prorate($price->amount * $quantity, $start, $end, $now);

            if ($charge !== 0) {
                $line(__('Remaining time on :qty × :name after :date', ['qty' => $quantity, 'name' => $price->name, 'date' => $date]), $priceId, $quantity, $price->amount, $charge);
            }
        }
    }

    protected function syncItems(self $subscription, array $newQuantities, Collection $prices): void
    {
        $subscription->items()->whereNotIn('price', array_keys($newQuantities))->delete();

        foreach ($newQuantities as $priceId => $quantity) {
            $subscription->items()->updateOrCreate(['price' => $priceId], [
                'product' => $prices[$priceId]->product,
                'quantity' => $quantity,
                'unit_amount' => $prices[$priceId]->amount,
            ]);
        }
    }

    /**
     * Invoice pending lines (and, for a new cycle, the items) now and charge them.
     *
     * @throws \CashierCore\Exceptions\IncompletePayment
     */
    protected function invoiceNow(bool $newCycle): ?Invoice
    {
        $invoice = app(InvoiceBuilder::class)->forSubscription(
            $this,
            $newCycle ? 'subscription_cycle' : 'subscription_update',
            $newCycle ? 's:'.$this->id.':cycle:'.$this->current_period_start->getTimestamp() : null,
            $newCycle ? $this->current_period_start : null,
            $newCycle ? $this->current_period_end : null,
            includeItems: $newCycle,
        );

        if ($invoice->isOpen() && $invoice->amount_due > 0) {
            app(PaymentProcessor::class)->collectInvoice($invoice, throw: true, paymentMethod: $this->chargeablePaymentMethod());
        }

        return $invoice;
    }

    // ------------------------------------------------------------------ trials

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

    // ---------------------------------------------------------- cancel & resume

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

    // ------------------------------------------------------------------- pause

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

    // ----------------------------------------------------------------- coupons

    /**
     * Apply a coupon to this subscription's future invoices.
     *
     * @throws \CashierCore\Exceptions\InvalidCoupon
     */
    public function applyCoupon(string $code): Discount
    {
        return Coupons::redeem($this->billable, $code, $this->id);
    }

    public function discount(): ?Discount
    {
        return Discount::query()->where('subscription_id', $this->id)->active()->latest('id')->first();
    }

    // ---------------------------------------------------------------- payments

    /**
     * Use another card for this subscription. Retries an outstanding invoice right away.
     */
    public function updatePaymentMethod(PaymentMethod $paymentMethod): static
    {
        $this->forceFill(['payment_method_id' => $paymentMethod->id])->save();

        if (config('cashier.dunning.retry_on_payment_method_update', true)) {
            // Outstanding invoices (e.g. after a hard decline) are retried on the next billing run.
            $this->invoices()->open()->where('amount_due', '>', 0)->update(['next_payment_attempt_at' => Carbon::now()]);
        }

        return $this;
    }

    /**
     * Pay the outstanding invoice now with the subscription's card.
     *
     * @throws \CashierCore\Exceptions\IncompletePayment
     */
    public function retryPayment(): ?Payment
    {
        $invoice = $this->invoices()->open()->where('amount_due', '>', 0)->first();

        return $invoice
            ? app(PaymentProcessor::class)->collectInvoice($invoice, throw: true, paymentMethod: $this->chargeablePaymentMethod())
            : null;
    }

    public function chargeablePaymentMethod(): ?PaymentMethod
    {
        return $this->paymentMethod ?? $this->billable->defaultPaymentMethod();
    }

    // ---------------------------------------------------------------- previews

    /**
     * Preview the next renewal invoice (not saved).
     */
    public function upcomingInvoice(): ?Invoice
    {
        if ($this->canceled() || $this->paused()) {
            return null;
        }

        return $this->previewInvoice();
    }

    /**
     * Preview the next renewal invoice, optionally with other prices (not saved).
     *
     * @param  string|array|null  $prices
     */
    public function previewInvoice(string|array|null $prices = null): Invoice
    {
        $quantities = $prices === null ? $this->currentQuantities() : collect((array) $prices)
            ->mapWithKeys(fn ($value, $key) => is_int($key) ? [$value => 1] : [$key => $value])->all();

        $start = $this->current_period_end ?? Carbon::now();
        $end = PeriodCalculator::nextBoundary($this->billing_cycle_anchor ?? $start, $this->interval, $this->interval_count, $start);

        $lines = collect();

        foreach ($quantities as $priceId => $quantity) {
            $item = $this->items->firstWhere('price', $priceId);
            $price = Cashier::findPrice($priceId);
            $unit = $prices === null && $item ? $item->unit_amount : $price->amount;

            $lines->push(new InvoiceLine([
                'description' => ($quantity > 1 ? $quantity.' × ' : '').$price->name,
                'price' => $priceId,
                'quantity' => $quantity,
                'unit_amount' => $unit,
                'amount' => $unit * $quantity,
                'currency' => $this->currency,
                'period_start' => $start,
                'period_end' => $end,
            ]));
        }

        InvoiceLine::query()->pending()->where('subscription_id', $this->id)->get()->each(fn ($line) => $lines->push($line));

        $total = (int) $lines->sum('amount');

        $invoice = new Invoice([
            'billable_type' => $this->billable_type,
            'billable_id' => $this->billable_id,
            'subscription_id' => $this->id,
            'status' => InvoiceStatus::Draft,
            'billing_reason' => 'subscription_cycle',
            'currency' => $this->currency,
            'period_start' => $start,
            'period_end' => $end,
            'subtotal' => $total,
            'total' => $total,
            'amount_due' => max(0, $total),
        ]);

        return $invoice->setRelation('lines', $lines);
    }

    // ----------------------------------------------------------------- helpers

    /**
     * @return array<string, int>
     */
    protected function currentQuantities(): array
    {
        return $this->items->mapWithKeys(fn (SubscriptionItem $item) => [$item->price => $item->quantity])->all();
    }

    protected function singleItem(?string $price): SubscriptionItem
    {
        if ($price !== null) {
            return $this->findItemOrFail($price);
        }

        if ($this->hasMultiplePrices()) {
            throw SubscriptionUpdateFailure::multiplePrices($this);
        }

        return $this->items->first();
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

    protected function assertCompatible(Collection $prices): void
    {
        if ($prices->isEmpty()) {
            throw SubscriptionUpdateFailure::mismatchedPrices('at least one price is required');
        }

        if ($prices->pluck('currency')->unique()->count() > 1 || $prices->first()->currency !== $this->currency) {
            throw SubscriptionUpdateFailure::mismatchedPrices('currencies differ');
        }

        $intervals = $prices->map(fn (Price $price) => $price->interval?->value.'/'.$price->intervalCount)->unique();

        if ($intervals->count() > 1 || $prices->first()->interval === null) {
            throw SubscriptionUpdateFailure::mismatchedPrices('intervals differ or a price is not recurring');
        }
    }

    /**
     * Whether a payment for this subscription is still being processed by the gateway.
     */
    public function hasPaymentInFlight(): bool
    {
        return $this->payments()->where('status', PaymentStatus::Processing)->exists();
    }
}
