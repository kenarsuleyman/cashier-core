<?php

namespace CashierCore\Billing;

use CashierCore\Models\BalanceTransaction;
use CashierCore\Models\Invoice;
use Illuminate\Database\Eloquent\Model;

/**
 * The customer balance ledger. Negative balances are credits owed to the customer.
 */
final class Balance
{
    public static function current(Model $billable, string $currency, bool $lock = false): int
    {
        $query = BalanceTransaction::query()
            ->where('billable_type', $billable->getMorphClass())
            ->where('billable_id', $billable->getKey())
            ->where('currency', strtoupper($currency))
            ->orderByDesc('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        return (int) ($query->value('ending_balance') ?? 0);
    }

    public static function record(Model $billable, string $currency, int $amount, string $type, ?string $description = null, ?Invoice $invoice = null): BalanceTransaction
    {
        $current = self::current($billable, $currency, lock: true);

        return BalanceTransaction::create([
            'billable_type' => $billable->getMorphClass(),
            'billable_id' => $billable->getKey(),
            'currency' => strtoupper($currency),
            'amount' => $amount,
            'type' => $type,
            'invoice_id' => $invoice?->id,
            'ending_balance' => $current + $amount,
            'description' => $description,
        ]);
    }
}
