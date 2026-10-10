<?php

namespace CashierCore\Models;

use CashierCore\Billing\InvoiceBuilder;
use CashierCore\Billing\PaymentProcessor;
use CashierCore\Cashier;
use CashierCore\Enums\InvoiceStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A local invoice / receipt. Gateways have no invoice objects; every charge of the
 * engine is made for an invoice.
 *
 * @property string|null $number
 * @property InvoiceStatus $status
 * @property string $billing_reason subscription_create|subscription_cycle|subscription_update|manual
 * @property string $currency
 * @property int $subtotal
 * @property int $discount_total
 * @property int $tax_total
 * @property int $starting_balance
 * @property int $total
 * @property int $amount_due
 * @property int $amount_paid
 * @property int $attempt_count
 * @property \Illuminate\Support\Carbon|null $next_payment_attempt_at
 * @property \Illuminate\Support\Carbon|null $period_start
 * @property \Illuminate\Support\Carbon|null $period_end
 * @property \Illuminate\Support\Carbon|null $paid_at
 */
class Invoice extends Model
{
    protected $table = 'cashier_invoices';

    protected $guarded = [];

    protected $casts = [
        'status' => InvoiceStatus::class,
        'auto_collect' => 'boolean',
        'customer_snapshot' => 'array',
        'period_start' => 'datetime',
        'period_end' => 'datetime',
        'next_payment_attempt_at' => 'datetime',
        'finalized_at' => 'datetime',
        'paid_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public function billable()
    {
        return $this->morphTo();
    }

    public function owner()
    {
        return $this->billable();
    }

    public function subscription()
    {
        return $this->belongsTo(Cashier::$subscriptionModel);
    }

    public function lines()
    {
        return $this->hasMany(InvoiceLine::class)->orderBy('id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class)->orderByDesc('created_at');
    }

    public function scopeOpen(Builder $query): void
    {
        $query->where('status', InvoiceStatus::Open);
    }

    public function isOpen(): bool
    {
        return $this->status === InvoiceStatus::Open;
    }

    public function isPaid(): bool
    {
        return $this->status === InvoiceStatus::Paid;
    }

    public function isVoid(): bool
    {
        return $this->status === InvoiceStatus::Void;
    }

    public function isDraft(): bool
    {
        return $this->status === InvoiceStatus::Draft;
    }

    public function total(): string
    {
        return Cashier::formatAmount($this->total, $this->currency);
    }

    public function rawTotal(): int
    {
        return $this->total;
    }

    public function subtotal(): string
    {
        return Cashier::formatAmount($this->subtotal, $this->currency);
    }

    public function amountDue(): string
    {
        return Cashier::formatAmount($this->amount_due, $this->currency);
    }

    public function rawAmountDue(): int
    {
        return $this->amount_due;
    }

    public function date(): \Illuminate\Support\Carbon
    {
        return $this->finalized_at ?? $this->created_at;
    }

    /**
     * Charge the invoice now with the subscription's (or customer's default) card.
     */
    public function pay(): Payment
    {
        return app(PaymentProcessor::class)->collectInvoice($this, throw: true);
    }

    /**
     * The receipt as a view.
     */
    public function view(array $data = []): \Illuminate\Contracts\View\View
    {
        return \Illuminate\Support\Facades\View::make('cashier::receipt', array_merge($data, ['invoice' => $this->loadMissing('lines')]));
    }

    /**
     * The receipt as PDF bytes.
     */
    public function pdf(array $data = [], array $options = []): string
    {
        return app(\CashierCore\Contracts\InvoiceRenderer::class)->render($this, $data, $options + ['paper' => config('cashier.invoices.paper', 'A4')]);
    }

    public function download(array $data = [], ?string $filename = null): \Symfony\Component\HttpFoundation\Response
    {
        $filename ??= ($this->number ?? 'invoice-'.$this->id).'.pdf';

        return new \Symfony\Component\HttpFoundation\Response($this->pdf($data), 200, [
            'Content-Description' => 'File Transfer',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Transfer-Encoding' => 'binary',
            'Content-Type' => 'application/pdf',
            'X-Vapor-Base64-Encode' => 'True',
        ]);
    }

    public function downloadAs(string $filename, array $data = []): \Symfony\Component\HttpFoundation\Response
    {
        return $this->download($data, $filename);
    }

    /**
     * Void an open invoice: it will no longer be collected.
     */
    public function void(): static
    {
        app(InvoiceBuilder::class)->void($this);

        return $this;
    }

    /**
     * A signed link (valid 7 days) where the customer pays this invoice (3DS / hosted page).
     *
     * @param  array{success_url?: string|null, cancel_url?: string|null, new_card?: bool}  $parameters
     */
    public function payUrl(array $parameters = []): string
    {
        return \Illuminate\Support\Facades\URL::temporarySignedRoute(
            'cashier.invoices.pay',
            now()->addDays(7),
            ['invoice' => $this->id] + array_filter($parameters, fn ($value) => $value !== null),
        );
    }
}
