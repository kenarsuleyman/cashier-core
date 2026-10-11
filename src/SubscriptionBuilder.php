<?php

namespace CashierCore;

use Carbon\CarbonInterface;
use CashierCore\Billing\Coupons;
use CashierCore\Billing\InvoiceBuilder;
use CashierCore\Billing\PaymentProcessor;
use CashierCore\Billing\PeriodCalculator;
use CashierCore\Billing\ProrationCalculator;
use CashierCore\Concerns\Prorates;
use CashierCore\Enums\ProrationBehavior;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Events\SubscriptionCreated;
use CashierCore\Exceptions\InvalidCustomer;
use CashierCore\Exceptions\SubscriptionUpdateFailure;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\Money;
use CashierCore\Models\Invoice;
use CashierCore\Models\InvoiceLine;
use CashierCore\Models\PaymentMethod;
use CashierCore\Models\Subscription;
use CashierCore\Prices\Price;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Creates subscriptions:
 *
 *   $user->newSubscription('default', 'pro-monthly')->trialDays(14)->create();
 *   $user->newSubscription('default', ['seats' => 5])->create($paymentMethod);
 *   return $user->newSubscription('default', 'pro-monthly')->checkout(['success_url' => ...]);
 */
class SubscriptionBuilder
{
    use Prorates;

    /** @var array<string, int> price id => quantity */
    protected array $items = [];

    protected ?Carbon $trialEndsAt = null;

    protected bool $skipTrial = false;

    protected ?Carbon $anchor = null;

    protected array $metadata = [];

    protected ?string $gateway = null;

    protected ?string $coupon = null;

    /**
     * @param  string|array<int|string, string|int>  $prices
     */
    public function __construct(protected Model $owner, protected string $type, string|array $prices = [])
    {
        foreach ((array) $prices as $key => $value) {
            is_int($key) ? $this->price($value) : $this->price($key, (int) $value);
        }
    }

    public function price(string $price, int $quantity = 1): static
    {
        $this->items[$price] = $quantity;

        return $this;
    }

    public function quantity(int $quantity, ?string $price = null): static
    {
        $price ??= array_key_last($this->items);
        $this->items[$price] = $quantity;

        return $this;
    }

    public function trialDays(int $days): static
    {
        $this->trialEndsAt = Carbon::now()->addDays($days);

        return $this;
    }

    public function trialUntil(CarbonInterface $date): static
    {
        $this->trialEndsAt = Cashier::normalizeDate($date);

        return $this;
    }

    public function skipTrial(): static
    {
        $this->skipTrial = true;

        return $this;
    }

    /**
     * Bill on a fixed date (e.g. the 1st of the month). The time until then is prorated
     * unless noProrate() is used, in which case it is free.
     */
    public function anchorBillingCycleOn(CarbonInterface $date): static
    {
        $this->anchor = Cashier::normalizeDate($date);

        return $this;
    }

    public function withMetadata(array $metadata): static
    {
        $this->metadata = $metadata;

        return $this;
    }

    /**
     * Apply a coupon to the new subscription (validated when it is created).
     */
    public function withCoupon(?string $code): static
    {
        $this->coupon = $code;

        return $this;
    }

    public function gateway(string $gateway): static
    {
        $this->gateway = $gateway;

        return $this;
    }

    /**
     * Create the subscription and charge the first invoice with a stored card.
     *
     * @param  PaymentMethod|int|string|CardData|null  $paymentMethod  null = the default card (optional during a trial).
     *
     * @throws \CashierCore\Exceptions\IncompletePayment when the first payment fails; the subscription stays incomplete.
     */
    public function create(PaymentMethod|int|string|CardData|null $paymentMethod = null): Subscription
    {
        $paymentMethod = $this->resolvePaymentMethod($paymentMethod);

        if (! $paymentMethod && ! $this->trialEnd()) {
            throw InvalidCustomer::noPaymentMethod($this->owner);
        }

        [$subscription, $invoice] = $this->store($paymentMethod);

        if ($invoice && $invoice->isOpen()) {
            app(PaymentProcessor::class)->collectInvoice($invoice, throw: true, paymentMethod: $paymentMethod);
        }

        return $subscription->refresh();
    }

    /**
     * Create the subscription with the default card.
     */
    public function add(): Subscription
    {
        return $this->create();
    }

    /**
     * Create the subscription and let the customer pay the first invoice on a 3DS / hosted page.
     * The card used is saved and charged for renewals.
     *
     * Options (see PaymentOptions): success_url, cancel_url, card (CardData for the gateway's 3DS page; omit
     * for its hosted page), installments, metadata.
     */
    public function checkout(array|PaymentOptions $options = []): Checkout
    {
        $options = PaymentOptions::from($options)->toArray();

        if ($this->trialEnd()) {
            throw new SubscriptionUpdateFailure('Subscriptions with a trial must be created with create(); collect a card first.');
        }

        [$subscription, $invoice] = $this->store(null);

        return app(PaymentProcessor::class)->beginOnSession(
            $this->owner,
            new Money($invoice->amount_due, $invoice->currency),
            $options['card'] ?? null,
            ['save_card' => true, 'gateway' => $subscription->gateway] + $options,
            $invoice,
        );
    }

    /**
     * Persist the subscription, its items and the first invoice (when not on trial).
     *
     * @return array{0: Subscription, 1: Invoice|null}
     */
    protected function store(?PaymentMethod $paymentMethod): array
    {
        $prices = $this->prices();
        /** @var Price $first */
        $first = reset($prices);
        $now = Carbon::now();
        $trialEnd = $this->trialEnd();

        $anchor = $this->anchor ?? $trialEnd ?? $now;
        $periodEnd = $trialEnd ?? ($this->anchor && $this->anchor->gt($now)
            ? $this->anchor
            : PeriodCalculator::nextBoundary($anchor, $first->interval, $first->intervalCount, $now));

        return DB::transaction(function () use ($prices, $first, $now, $trialEnd, $anchor, $periodEnd, $paymentMethod) {
            $subscription = $this->owner->subscriptions()->create([
                'type' => $this->type,
                'status' => $trialEnd ? SubscriptionStatus::Trialing : SubscriptionStatus::Incomplete,
                'gateway' => $paymentMethod?->gateway ?? $this->gateway ?? config('cashier.gateway'),
                'payment_method_id' => $paymentMethod?->id,
                'currency' => $first->currency,
                'interval' => $first->interval,
                'interval_count' => $first->intervalCount,
                'billing_cycle_anchor' => $anchor,
                'current_period_start' => $now,
                'current_period_end' => $periodEnd,
                'trial_ends_at' => $trialEnd,
                'incomplete_expires_at' => $trialEnd ? null : $now->copy()->addHours((int) config('cashier.incomplete_expires_after_hours', 23)),
                'metadata' => $this->metadata ?: null,
            ]);

            foreach ($prices as $id => $price) {
                $subscription->items()->create([
                    'price' => $id,
                    'product' => $price->product,
                    'quantity' => $this->items[$id],
                    'unit_amount' => $price->amount,
                ]);
            }

            $subscription->load('items');

            if ($this->coupon) {
                Coupons::redeem($this->owner, $this->coupon, $subscription->id);
            }

            if (method_exists($this->owner, 'onGenericTrial') && $this->owner->onGenericTrial()) {
                $this->owner->forceFill(['trial_ends_at' => null])->save();
            }

            $invoice = null;

            if (! $trialEnd) {
                $invoice = $this->firstInvoice($subscription, $now, $periodEnd);
            }

            SubscriptionCreated::dispatch($subscription);

            if ($invoice?->isPaid()) {
                $subscription->forceFill(['status' => SubscriptionStatus::Active, 'incomplete_expires_at' => null])->save();
            }

            return [$subscription, $invoice];
        });
    }

    /**
     * The first invoice: a full period, or a prorated stub until the billing anchor.
     */
    protected function firstInvoice(Subscription $subscription, CarbonInterface $now, CarbonInterface $periodEnd): Invoice
    {
        $stub = $this->anchor && $this->anchor->gt($now);

        if ($stub) {
            // The stub is the tail end of a full period that ends on the anchor.
            $fullPeriodBefore = PeriodCalculator::boundary($this->anchor, $subscription->interval, $subscription->interval_count, -1);

            foreach ($subscription->items as $item) {
                $amount = $this->prorationBehavior() === ProrationBehavior::None
                    ? 0
                    : ProrationCalculator::prorate($item->unit_amount * $item->quantity, $fullPeriodBefore, $this->anchor, $now);

                InvoiceLine::create([
                    'billable_type' => $subscription->billable_type,
                    'billable_id' => $subscription->billable_id,
                    'subscription_id' => $subscription->id,
                    'subscription_item_id' => $item->id,
                    'price' => $item->price,
                    'description' => __(':name (until :date)', ['name' => Cashier::findPrice($item->price)->name, 'date' => $this->anchor->copy()->setTimezone(Cashier::timezone())->format('d.m.Y')]),
                    'quantity' => $item->quantity,
                    'unit_amount' => $item->unit_amount,
                    'amount' => $amount,
                    'currency' => $subscription->currency,
                    'proration' => true,
                    'period_start' => $now,
                    'period_end' => $this->anchor,
                ]);
            }
        }

        return app(InvoiceBuilder::class)->forSubscription(
            $subscription,
            'subscription_create',
            's:'.$subscription->id.':create',
            $now,
            $periodEnd,
            includeItems: ! $stub,
        );
    }

    protected function trialEnd(): ?Carbon
    {
        if ($this->skipTrial) {
            return null;
        }

        if ($this->trialEndsAt) {
            return $this->trialEndsAt->isFuture() ? $this->trialEndsAt : null;
        }

        $days = max(array_map(fn (Price $price) => $price->trialDays, $this->prices()));

        return $days > 0 ? Carbon::now()->addDays($days) : null;
    }

    /**
     * @return array<string, Price>
     */
    protected function prices(): array
    {
        if ($this->items === []) {
            throw SubscriptionUpdateFailure::mismatchedPrices('at least one price is required');
        }

        $prices = [];

        foreach (array_keys($this->items) as $id) {
            $prices[$id] = Cashier::findPrice($id);
        }

        $first = reset($prices);

        foreach ($prices as $price) {
            if (! $price->recurring()) {
                throw SubscriptionUpdateFailure::mismatchedPrices("price [{$price->id}] is not recurring");
            }

            if ($price->currency !== $first->currency || $price->interval !== $first->interval || $price->intervalCount !== $first->intervalCount) {
                throw SubscriptionUpdateFailure::mismatchedPrices("price [{$price->id}] differs from [{$first->id}]");
            }
        }

        return $prices;
    }

    protected function resolvePaymentMethod(PaymentMethod|int|string|CardData|null $paymentMethod): ?PaymentMethod
    {
        return match (true) {
            $paymentMethod instanceof PaymentMethod => $paymentMethod,
            $paymentMethod instanceof CardData => $this->owner->addPaymentMethod($paymentMethod, gateway: $this->gateway),
            $paymentMethod !== null => $this->owner->findPaymentMethod($paymentMethod),
            default => $this->owner->defaultPaymentMethod(),
        };
    }
}
