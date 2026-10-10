<?php

namespace CashierCore\Billing;

use Carbon\CarbonInterface;
use CashierCore\Cashier;
use CashierCore\Enums\InvoiceStatus;
use CashierCore\Events\InvoiceFinalized;
use CashierCore\Events\InvoicePaid;
use CashierCore\Models\BalanceTransaction;
use CashierCore\Models\Invoice;
use CashierCore\Models\InvoiceLine;
use CashierCore\Models\Payment;
use CashierCore\Models\Subscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Creates, finalizes, pays and voids local invoices.
 *
 * Callers are responsible for locking the subscription row when creating
 * subscription invoices; the unique period_key is the final guard.
 */
class InvoiceBuilder
{
    /**
     * Invoice a subscription: its items for the given period (optional) plus all
     * pending lines of the subscription.
     */
    public function forSubscription(
        Subscription $subscription,
        string $billingReason,
        ?string $periodKey,
        ?CarbonInterface $periodStart,
        ?CarbonInterface $periodEnd,
        bool $includeItems = true,
    ): Invoice {
        $invoice = $this->draft($subscription->billable, $subscription->currency, $billingReason, $subscription, $periodKey, $periodStart, $periodEnd);

        if ($includeItems) {
            foreach ($subscription->items as $item) {
                $price = Cashier::findPrice($item->price);

                $invoice->lines()->create([
                    'billable_type' => $invoice->billable_type,
                    'billable_id' => $invoice->billable_id,
                    'subscription_id' => $subscription->id,
                    'subscription_item_id' => $item->id,
                    'price' => $item->price,
                    'description' => ($item->quantity > 1 ? $item->quantity.' × ' : '').$price->name,
                    'quantity' => $item->quantity,
                    'unit_amount' => $item->unit_amount,
                    'amount' => $item->unit_amount * $item->quantity,
                    'currency' => $subscription->currency,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'tax_rate' => $price->taxRate,
                ]);
            }
        }

        InvoiceLine::query()
            ->pending()
            ->where('subscription_id', $subscription->id)
            ->update(['invoice_id' => $invoice->id]);

        return $this->finalize($invoice);
    }

    /**
     * Invoice the billable's pending lines that do not belong to a subscription (tabs).
     */
    public function forPendingLines(Model $billable, string $currency): ?Invoice
    {
        $pending = InvoiceLine::query()
            ->pending()
            ->whereNull('subscription_id')
            ->where('billable_type', $billable->getMorphClass())
            ->where('billable_id', $billable->getKey())
            ->where('currency', $currency);

        if (! $pending->exists()) {
            return null;
        }

        $invoice = $this->draft($billable, $currency, 'manual');

        $pending->update(['invoice_id' => $invoice->id]);

        return $this->finalize($invoice);
    }

    /**
     * Compute totals, apply the customer balance, number the invoice and open it.
     */
    public function finalize(Invoice $invoice): Invoice
    {
        return DB::transaction(function () use ($invoice) {
            $invoice->load('lines');

            $subtotal = (int) $invoice->lines->sum('amount');
            $discount = Coupons::apply($invoice);
            $tax = (int) $invoice->lines->sum(fn (InvoiceLine $line) => $this->includedTax($line));
            $total = $subtotal - $discount;

            $balance = Balance::current($invoice->billable, $invoice->currency, lock: true);
            $amountDue = $total;

            if ($total < 0) {
                // Net credit (e.g. a downgrade): nothing to charge, credit the customer.
                Balance::record($invoice->billable, $invoice->currency, $total, 'invoice_credit', __('Credit from invoice'), $invoice);
                $amountDue = 0;
            } elseif ($balance < 0 && $total > 0) {
                $applied = min(-$balance, $total);
                Balance::record($invoice->billable, $invoice->currency, $applied, 'applied_to_invoice', __('Applied to invoice'), $invoice);
                $amountDue = $total - $applied;
            } elseif ($balance > 0) {
                // Debt carried over (e.g. an amount below the gateway minimum).
                Balance::record($invoice->billable, $invoice->currency, -$balance, 'applied_to_invoice', __('Added to invoice'), $invoice);
                $amountDue = $total + $balance;
            }

            $minimum = $this->minimumCharge($invoice);

            if ($amountDue > 0 && $amountDue < $minimum) {
                // Too small to charge: carry it to the customer's balance.
                Balance::record($invoice->billable, $invoice->currency, $amountDue, 'carried_forward', __('Carried to next invoice'), $invoice);
                $amountDue = 0;
            }

            $invoice->forceFill([
                'number' => $invoice->number ?? $this->nextNumber(),
                'subtotal' => $subtotal,
                'discount_total' => $discount,
                'tax_total' => $tax,
                'starting_balance' => $balance,
                'total' => $total,
                'amount_due' => $amountDue,
                'status' => InvoiceStatus::Open,
                'finalized_at' => now(),
                'next_payment_attempt_at' => $amountDue > 0 ? now() : null,
                'customer_snapshot' => $this->snapshot($invoice->billable),
            ])->save();

            InvoiceFinalized::dispatch($invoice);

            if ($amountDue === 0) {
                $this->markPaid($invoice);
            }

            return $invoice;
        });
    }

    public function markPaid(Invoice $invoice, ?Payment $payment = null): Invoice
    {
        if ($invoice->isPaid()) {
            return $invoice;
        }

        $invoice->forceFill([
            'status' => InvoiceStatus::Paid,
            'amount_paid' => $payment?->amount ?? $invoice->amount_due,
            'paid_at' => now(),
            'next_payment_attempt_at' => null,
        ])->save();

        InvoicePaid::dispatch($invoice, $payment);

        return $invoice;
    }

    /**
     * Void an open invoice and give back any balance it consumed.
     */
    public function void(Invoice $invoice, InvoiceStatus $status = InvoiceStatus::Void): Invoice
    {
        if (! $invoice->isOpen() && ! $invoice->isDraft()) {
            return $invoice;
        }

        DB::transaction(function () use ($invoice, $status) {
            $applied = BalanceTransaction::query()->where('invoice_id', $invoice->id)->sum('amount');

            if ((int) $applied !== 0) {
                Balance::record($invoice->billable, $invoice->currency, -(int) $applied, 'invoice_voided', __('Invoice voided'), $invoice);
            }

            $invoice->forceFill([
                'status' => $status,
                'voided_at' => now(),
                'next_payment_attempt_at' => null,
            ])->save();
        });

        return $invoice;
    }

    protected function draft(
        Model $billable,
        string $currency,
        string $billingReason,
        ?Subscription $subscription = null,
        ?string $periodKey = null,
        ?CarbonInterface $periodStart = null,
        ?CarbonInterface $periodEnd = null,
    ): Invoice {
        return Invoice::create([
            'billable_type' => $billable->getMorphClass(),
            'billable_id' => $billable->getKey(),
            'subscription_id' => $subscription?->id,
            'status' => InvoiceStatus::Draft,
            'billing_reason' => $billingReason,
            'period_key' => $periodKey,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'currency' => strtoupper($currency),
        ]);
    }

    /**
     * Gapless invoice number per series and year, e.g. INV-2026-000042.
     */
    protected function nextNumber(): string
    {
        $series = config('cashier.invoices.series', 'INV');
        $year = (int) now()->setTimezone(Cashier::timezone())->format('Y');

        DB::table('cashier_invoice_sequences')->insertOrIgnore(['series' => $series, 'year' => $year, 'last_number' => 0]);

        $row = DB::table('cashier_invoice_sequences')->where(['series' => $series, 'year' => $year])->lockForUpdate()->first();
        $next = $row->last_number + 1;

        DB::table('cashier_invoice_sequences')->where(['series' => $series, 'year' => $year])->update(['last_number' => $next]);

        return sprintf('%s-%d-%06d', $series, $year, $next);
    }

    /**
     * Tax included in a line amount (prices are tax inclusive).
     */
    protected function includedTax(InvoiceLine $line): int
    {
        if (! $line->tax_rate) {
            return 0;
        }

        $net = $line->amount - (int) $line->discount_amount;

        return $net - (int) round($net * 100 / (100 + $line->tax_rate));
    }

    protected function minimumCharge(Invoice $invoice): int
    {
        $gateway = $invoice->subscription?->gateway ?? config('cashier.gateway');

        try {
            return Cashier::gateway($gateway)->capabilities()->minimumCharge;
        } catch (\Throwable) {
            return 0;
        }
    }

    protected function snapshot(Model $billable): ?array
    {
        if (! method_exists($billable, 'cashierCustomerSnapshot')) {
            return null;
        }

        return $billable->cashierCustomerSnapshot();
    }
}
