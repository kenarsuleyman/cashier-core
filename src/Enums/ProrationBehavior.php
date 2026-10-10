<?php

namespace CashierCore\Enums;

enum ProrationBehavior: string
{
    /** Create proration lines that are billed on the next invoice. */
    case CreateProrations = 'create_prorations';
    /** Create proration lines and invoice (charge) them immediately. */
    case AlwaysInvoice = 'always_invoice';
    /** Change prices without prorating. */
    case None = 'none';
}
