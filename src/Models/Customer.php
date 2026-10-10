<?php

namespace CashierCore\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A billable's identity at one gateway.
 *
 * @property int $id
 * @property string $gateway
 * @property string|null $reference
 */
class Customer extends Model
{
    protected $table = 'cashier_customers';

    protected $guarded = [];

    public function billable()
    {
        return $this->morphTo();
    }

    public function paymentMethods()
    {
        return $this->hasMany(PaymentMethod::class, 'customer_id');
    }
}
