<?php

namespace CashierCore\Concerns;

use CashierCore\Billing\InvoiceBuilder;
use CashierCore\Billing\PaymentProcessor;
use CashierCore\Enums\InvoiceStatus;
use CashierCore\Models\Invoice;
use CashierCore\Models\InvoiceLine;
use Illuminate\Database\Eloquent\ModelNotFoundException;

trait ManagesInvoices
{
    public function cashierInvoices()
    {
        return $this->morphMany(Invoice::class, 'billable')->orderByDesc('id');
    }

    /**
     * Finalized invoices (open, paid, void, uncollectible).
     */
    public function invoices(bool $includePending = false)
    {
        return $this->cashierInvoices()
            ->when(! $includePending, fn ($query) => $query->whereIn('status', [InvoiceStatus::Paid, InvoiceStatus::Void, InvoiceStatus::Uncollectible]))
            ->get();
    }

    public function invoicesIncludingPending()
    {
        return $this->invoices(true);
    }

    public function findInvoice(int|string $id): ?Invoice
    {
        return $this->cashierInvoices()->where(fn ($query) => $query->whereKey($id)->orWhere('number', $id))->first();
    }

    public function findInvoiceOrFail(int|string $id): Invoice
    {
        return $this->findInvoice($id) ?? throw (new ModelNotFoundException)->setModel(Invoice::class, [$id]);
    }

    /**
     * Add a one-off line to the customer's next invoice.
     */
    public function tab(string $description, int $amount, array $options = []): InvoiceLine
    {
        return InvoiceLine::create([
            'billable_type' => $this->getMorphClass(),
            'billable_id' => $this->getKey(),
            'subscription_id' => $options['subscription_id'] ?? null,
            'description' => $description,
            'quantity' => $options['quantity'] ?? 1,
            'unit_amount' => $amount,
            'amount' => $amount * ($options['quantity'] ?? 1),
            'currency' => strtoupper($options['currency'] ?? $this->cashierPreferredCurrency()),
            'tax_rate' => $options['tax_rate'] ?? null,
        ]);
    }

    /**
     * Invoice pending tabs now and charge the default card.
     *
     * @throws \CashierCore\Exceptions\IncompletePayment
     */
    public function invoice(array $options = []): ?Invoice
    {
        $invoice = app(InvoiceBuilder::class)->forPendingLines($this, strtoupper($options['currency'] ?? $this->cashierPreferredCurrency()));

        if ($invoice && $invoice->isOpen()) {
            app(PaymentProcessor::class)->collectInvoice($invoice, throw: true);
        }

        return $invoice?->refresh();
    }

    /**
     * Invoice a single one-off amount now.
     *
     * @throws \CashierCore\Exceptions\IncompletePayment
     */
    public function invoiceFor(string $description, int $amount, array $options = []): ?Invoice
    {
        $this->tab($description, $amount, $options);

        return $this->invoice($options);
    }

    public function downloadInvoice(int|string $id, array $data = [], ?string $filename = null)
    {
        return $this->findInvoiceOrFail($id)->download($data, $filename);
    }
}
