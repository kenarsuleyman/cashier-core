<?php

namespace CashierCore\Models\Concerns;

use CashierCore\Billing\InvoiceBuilder;
use CashierCore\Billing\PaymentProcessor;
use CashierCore\Billing\PeriodCalculator;
use CashierCore\Billing\ProrationCalculator;
use CashierCore\Cashier;
use CashierCore\Enums\ProrationBehavior;
use CashierCore\Events\SubscriptionUpdated;
use CashierCore\Exceptions\SubscriptionUpdateFailure;
use CashierCore\Models\Invoice;
use CashierCore\Models\InvoiceLine;
use CashierCore\Models\Subscription;
use CashierCore\Models\SubscriptionItem;
use CashierCore\Prices\Price;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prices, quantities and swaps (with proration).
 *
 * @mixin \CashierCore\Models\Subscription
 */
trait ManagesSubscriptionItems
{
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
}
