<?php

namespace CashierCore\Models;

use CashierCore\Cashier;
use Illuminate\Database\Eloquent\Model;

/**
 * A change of the customer's balance. Negative amounts are credits owed to the customer.
 *
 * @property int $amount
 * @property int $ending_balance
 * @property string $currency
 * @property string $type adjustment|proration|applied_to_invoice
 */
class BalanceTransaction extends Model
{
    protected $table = 'cashier_balance_transactions';

    protected $guarded = [];

    public function billable()
    {
        return $this->morphTo();
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function amount(): string
    {
        return Cashier::formatAmount($this->amount, $this->currency);
    }

    public function endingBalance(): string
    {
        return Cashier::formatAmount($this->ending_balance, $this->currency);
    }
}
