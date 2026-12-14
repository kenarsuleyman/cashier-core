<?php

namespace CashierCore\Models;

use CashierCore\Cashier;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $amount
 * @property string $currency
 * @property string $status pending|succeeded|failed (pending: not answered yet, or accepted and settled later)
 */
class Refund extends Model
{
    protected $table = 'cashier_refunds';

    protected $guarded = [];

    protected $casts = [
        'raw' => 'array',
    ];

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }

    public function amount(): string
    {
        return Cashier::formatAmount($this->amount, $this->currency);
    }

    public function isSucceeded(): bool
    {
        return $this->status === 'succeeded';
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }
}
