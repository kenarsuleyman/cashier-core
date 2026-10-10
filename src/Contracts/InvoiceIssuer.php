<?php

namespace CashierCore\Contracts;

use CashierCore\Models\Invoice;

/**
 * Hook for legal invoicing (e-Arşiv / e-Fatura). Bind an implementation in your
 * service provider; it is called for every paid invoice. Cashier's own receipts are
 * not legal invoices. Make the implementation idempotent and preferably queued.
 */
interface InvoiceIssuer
{
    public function issue(Invoice $invoice): void;
}
