<?php

namespace CashierCore\Concerns;

use CashierCore\Billing\Coupons;
use CashierCore\Models\Discount;

trait AllowsCoupons
{
    public function discounts()
    {
        return $this->morphMany(Discount::class, 'billable')->latest('id');
    }

    /**
     * Apply a coupon to all of the customer's future invoices.
     *
     * @throws \CashierCore\Exceptions\InvalidCoupon
     */
    public function applyCoupon(string $code): Discount
    {
        return Coupons::redeem($this, $code);
    }

    /**
     * The customer-wide discount, if any.
     */
    public function discount(): ?Discount
    {
        return $this->discounts()->whereNull('subscription_id')->active()->first();
    }
}
