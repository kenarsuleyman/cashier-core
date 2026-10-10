<?php

namespace CashierCore\Contracts;

use CashierCore\Gateway\Data\Money;

interface SupportsInstallments
{
    /**
     * Installment options for an amount, optionally narrowed to a card BIN.
     */
    public function installmentOptions(Money $amount, ?string $bin = null): array;
}
