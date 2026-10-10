<?php

namespace CashierCore\Concerns;

use CashierCore\Billing\Balance;
use CashierCore\Cashier;
use CashierCore\Models\BalanceTransaction;

/**
 * The customer balance. Negative balances are credits applied to the next invoices.
 */
trait ManagesBalance
{
    public function balance(?string $currency = null): string
    {
        $currency ??= $this->cashierPreferredCurrency();

        return Cashier::formatAmount($this->rawBalance($currency), $currency);
    }

    public function rawBalance(?string $currency = null): int
    {
        return Balance::current($this, $currency ?? $this->cashierPreferredCurrency());
    }

    /**
     * Give the customer credit (minor units, positive).
     */
    public function creditBalance(int $amount, ?string $description = null, ?string $currency = null): BalanceTransaction
    {
        return Balance::record($this, $currency ?? $this->cashierPreferredCurrency(), -abs($amount), 'adjustment', $description);
    }

    /**
     * Add an amount the customer owes; it is added to the next invoice.
     */
    public function debitBalance(int $amount, ?string $description = null, ?string $currency = null): BalanceTransaction
    {
        return Balance::record($this, $currency ?? $this->cashierPreferredCurrency(), abs($amount), 'adjustment', $description);
    }

    public function balanceTransactions()
    {
        return $this->morphMany(BalanceTransaction::class, 'billable')->orderByDesc('id');
    }
}
