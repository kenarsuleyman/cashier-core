<?php

namespace CashierCore\Invoices;

use CashierCore\Contracts\InvoiceRenderer;
use CashierCore\Models\Invoice;
use Dompdf\Dompdf;
use Dompdf\Options;
use RuntimeException;

/**
 * Renders receipts with dompdf (composer require dompdf/dompdf).
 */
class DompdfInvoiceRenderer implements InvoiceRenderer
{
    public function render(Invoice $invoice, array $data = [], array $options = []): string
    {
        if (! class_exists(Dompdf::class)) {
            throw new RuntimeException('Rendering invoice PDFs requires dompdf: composer require dompdf/dompdf');
        }

        $dompdfOptions = new Options;
        $dompdfOptions->setChroot(base_path());
        $dompdfOptions->setIsRemoteEnabled((bool) ($options['remote_enabled'] ?? false));
        $dompdfOptions->setDefaultFont('DejaVu Sans'); // covers Turkish characters

        $dompdf = new Dompdf($dompdfOptions);
        $dompdf->setPaper($options['paper'] ?? config('cashier.invoices.paper', 'A4'));
        $dompdf->loadHtml($invoice->view($data)->render());
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
