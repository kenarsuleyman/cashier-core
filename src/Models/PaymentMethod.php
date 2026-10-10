<?php

namespace CashierCore\Models;

use CashierCore\Cashier;
use CashierCore\Gateway\Data\CardToken;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A card stored at a gateway.
 *
 * @property int $id
 * @property string $gateway
 * @property string $token
 * @property string|null $brand
 * @property string|null $type
 * @property string|null $last_four
 * @property int|null $exp_month
 * @property int|null $exp_year
 * @property bool $is_default
 */
class PaymentMethod extends Model
{
    use SoftDeletes;

    protected $table = 'cashier_payment_methods';

    protected $guarded = [];

    protected $hidden = ['token'];

    protected $attributes = ['is_default' => false];

    protected $casts = [
        'is_default' => 'boolean',
        'exp_month' => 'integer',
        'exp_year' => 'integer',
    ];

    public function billable()
    {
        return $this->morphTo();
    }

    public function owner()
    {
        return $this->billable();
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * Rebuild the gateway card token.
     */
    public function toCardToken(): CardToken
    {
        return new CardToken(
            gateway: $this->gateway,
            customerReference: (string) $this->customer->reference,
            token: $this->token,
            brand: $this->brand,
            type: $this->type,
            lastFour: $this->last_four,
            expiryMonth: $this->exp_month,
            expiryYear: $this->exp_year,
            bin: $this->bin,
            bankName: $this->bank,
            alias: $this->alias,
        );
    }

    /**
     * Determine if the card expires before the given date (default: end of this month).
     */
    public function expired(?\DateTimeInterface $at = null): bool
    {
        if (! $this->exp_month || ! $this->exp_year) {
            return false;
        }

        $at = $at ? now()->setTimestamp($at->getTimestamp()) : now();

        return $this->exp_year < (int) $at->format('Y')
            || ($this->exp_year === (int) $at->format('Y') && $this->exp_month < (int) $at->format('n'));
    }

    /**
     * Delete the card at the gateway and locally.
     */
    public function deleteFromGateway(): void
    {
        Cashier::gateway($this->gateway)->deleteCard($this->toCardToken());

        $this->delete();
    }
}
