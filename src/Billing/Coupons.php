<?php

namespace CashierCore\Billing;

use CashierCore\Exceptions\InvalidCoupon;
use CashierCore\Models\Coupon;
use CashierCore\Models\Discount;
use CashierCore\Models\Invoice;
use CashierCore\Models\InvoiceLine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

final class Coupons
{
    /**
     * Redeem a coupon for a customer (all invoices) or one subscription.
     */
    public static function redeem(Model $billable, string $code, ?int $subscriptionId = null): Discount
    {
        return DB::transaction(function () use ($billable, $code, $subscriptionId) {
            $coupon = Coupon::query()->where('code', $code)->lockForUpdate()->first();

            if (! $coupon || ! $coupon->isRedeemable()) {
                throw InvalidCoupon::notRedeemable($code);
            }

            // A new discount replaces the previous one at the same level.
            Discount::query()
                ->where('billable_type', $billable->getMorphClass())
                ->where('billable_id', $billable->getKey())
                ->where('subscription_id', $subscriptionId)
                ->active()
                ->update(['ends_at' => now()]);

            $coupon->increment('times_redeemed');

            return Discount::create([
                'coupon_id' => $coupon->id,
                'billable_type' => $billable->getMorphClass(),
                'billable_id' => $billable->getKey(),
                'subscription_id' => $subscriptionId,
                'remaining_cycles' => match ($coupon->duration) {
                    'once' => 1,
                    'repeating' => $coupon->duration_in_cycles ?? 1,
                    default => null,
                },
            ]);
        });
    }

    /**
     * Apply the subscription's (or else the customer's) active discount to an invoice's lines.
     * Proration lines are not discounted. Returns the total discount.
     */
    public static function apply(Invoice $invoice): int
    {
        $discount = self::activeDiscountFor($invoice);

        if (! $discount) {
            return 0;
        }

        $eligible = $invoice->lines->filter(fn (InvoiceLine $line) => $line->amount > 0
            && ! $line->proration
            && $discount->coupon->appliesTo($line->price));

        $base = (int) $eligible->sum('amount');
        $total = min($discount->coupon->discountFor($base, $invoice->currency), $base);

        if ($total <= 0) {
            return 0;
        }

        // Spread the discount over the eligible lines so receipts show it per line.
        $shares = LineItemAllocator::distribute($eligible->pluck('amount', 'id')->all(), $total);

        foreach ($eligible as $line) {
            $line->forceFill(['discount_amount' => $shares[$line->id] ?? 0])->save();
        }

        if (in_array($invoice->billing_reason, ['subscription_create', 'subscription_cycle', 'manual'], true)) {
            $discount->consume();
        }

        return $total;
    }

    protected static function activeDiscountFor(Invoice $invoice): ?Discount
    {
        $query = Discount::query()
            ->where('billable_type', $invoice->billable_type)
            ->where('billable_id', $invoice->billable_id)
            ->active()
            ->latest('id');

        if ($invoice->subscription_id) {
            $subscriptionDiscount = (clone $query)->where('subscription_id', $invoice->subscription_id)->first();

            if ($subscriptionDiscount) {
                return $subscriptionDiscount;
            }
        }

        return $query->whereNull('subscription_id')->first();
    }
}
