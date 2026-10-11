<?php

namespace CashierCore\Models\Concerns;

use CashierCore\Billing\Coupons;
use CashierCore\Billing\PaymentProcessor;
use CashierCore\Billing\PeriodCalculator;
use CashierCore\Cashier;
use CashierCore\Enums\InvoiceStatus;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Models\Discount;
use CashierCore\Models\Invoice;
use CashierCore\Models\InvoiceLine;
use CashierCore\Models\Payment;
use CashierCore\Models\PaymentMethod;
use Illuminate\Support\Carbon;

/**
 * Coupons, the payment method, retries and invoice previews.
 *
 * @mixin \CashierCore\Models\Subscription
 */
trait ManagesSubscriptionPayments
{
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

    /**
     * Whether a payment for this subscription is still being processed by the gateway.
     */
    public function hasPaymentInFlight(): bool
    {
        return $this->payments()->where('status', PaymentStatus::Processing)->exists();
    }
}
