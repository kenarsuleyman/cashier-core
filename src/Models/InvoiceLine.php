<?php

namespace CashierCore\Models;

use CashierCore\Cashier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A line on an invoice, or a pending line (invoice_id null) waiting for the next invoice.
 *
 * @property string $description
 * @property int $quantity
 * @property int $unit_amount
 * @property int $amount
 * @property string $currency
 * @property bool $proration
 */
class InvoiceLine extends Model
{
    protected $table = 'cashier_invoice_lines';

    protected $guarded = [];

    protected $casts = [
        'proration' => 'boolean',
        'period_start' => 'datetime',
        'period_end' => 'datetime',
        'tax_rate' => 'float',
    ];

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function subscription()
    {
        return $this->belongsTo(Cashier::$subscriptionModel);
    }

    public function scopePending(Builder $query): void
    {
        $query->whereNull('invoice_id');
    }

    public function total(): string
    {
        return Cashier::formatAmount($this->amount, $this->currency);
    }
}
