<?php

namespace CashierCore\Models;

use CashierCore\Cashier;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $code
 * @property string $name
 * @property float|null $percent_off
 * @property int|null $amount_off
 * @property string|null $currency
 * @property string $duration once|repeating|forever
 * @property int|null $duration_in_cycles
 * @property int|null $max_redemptions
 * @property int $times_redeemed
 * @property array|null $applies_to
 * @property bool $active
 */
class Coupon extends Model
{
    protected $table = 'cashier_coupons';

    protected $guarded = [];

    protected $casts = [
        'percent_off' => 'float',
        'amount_off' => 'integer',
        'applies_to' => 'array',
        'active' => 'boolean',
        'redeem_by' => 'datetime',
    ];

    public function isPercentage(): bool
    {
        return $this->percent_off !== null;
    }

    public function percentOff(): ?float
    {
        return $this->percent_off;
    }

    public function amountOff(): ?string
    {
        return $this->amount_off !== null ? Cashier::formatAmount($this->amount_off, $this->currency) : null;
    }

    /**
     * Whether the coupon can still be redeemed.
     */
    public function isRedeemable(): bool
    {
        return $this->active
            && ($this->redeem_by === null || $this->redeem_by->isFuture())
            && ($this->max_redemptions === null || $this->times_redeemed < $this->max_redemptions);
    }

    public function appliesTo(?string $price): bool
    {
        return empty($this->applies_to) || ($price !== null && in_array($price, $this->applies_to, true));
    }

    /**
     * Discount for an amount (minor units) in a currency.
     */
    public function discountFor(int $amount, string $currency): int
    {
        if ($amount <= 0) {
            return 0;
        }

        if ($this->isPercentage()) {
            return (int) round($amount * $this->percent_off / 100);
        }

        return strtoupper((string) $this->currency) === strtoupper($currency) ? min($this->amount_off, $amount) : 0;
    }
}
