<?php

namespace CashierCore\Contracts;

use CashierCore\Models\Invoice;

interface InvoiceRenderer
{
    /**
     * Render the invoice as a PDF and return its bytes.
     *
     * @param  array  $data  Extra view data (vendor, street, location, phone, email, url, vatNumber...).
     */
    public function render(Invoice $invoice, array $data = [], array $options = []): string;
}
