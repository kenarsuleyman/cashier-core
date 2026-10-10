<?php

namespace CashierCore\Billing;

use CashierCore\Gateway\Data\LineItem;
use CashierCore\Gateway\Data\Money;
use CashierCore\Models\Invoice;
use Illuminate\Support\Str;
use LogicException;

/**
 * Turns an invoice into gateway basket items.
 *
 * Gateways reject negative or zero items and require the items to add up exactly to
 * the charged amount. Discounts, credits and proration credits are therefore spread
 * over the positive lines (largest remainder method); a customer debt carried from
 * the balance becomes its own line.
 */
final class LineItemAllocator
{
    /**
     * @return list<LineItem>
     */
    public static function allocate(Invoice $invoice): array
    {
        $target = $invoice->amount_due;
        $currency = $invoice->currency;

        if ($target <= 0) {
            throw new LogicException("Invoice [{$invoice->id}] has nothing to charge.");
        }

        $positive = $invoice->lines->filter(fn ($line) => $line->amount > 0)->values();
        $positiveSum = (int) $positive->sum('amount');

        $amounts = [];

        if ($positiveSum === 0) {
            return [new LineItem('balance', __('Outstanding balance'), new Money($target, $currency))];
        }

        if ($target >= $positiveSum) {
            foreach ($positive as $line) {
                $amounts[$line->id] = $line->amount;
            }
        } else {
            $amounts = self::distribute($positive->pluck('amount', 'id')->all(), $target);
        }

        $items = [];

        foreach ($positive as $line) {
            if (($amounts[$line->id] ?? 0) > 0) {
                $items[] = new LineItem(
                    id: 'L'.$line->id,
                    name: Str::limit($line->description, 100, ''),
                    amount: new Money($amounts[$line->id], $currency),
                    category: $line->subscription_id ? 'Subscription' : 'General',
                );
            }
        }

        $debt = $target - array_sum($amounts);

        if ($debt > 0) {
            $items[] = new LineItem('balance', __('Previous balance'), new Money($debt, $currency));
        }

        return $items;
    }

    /**
     * Scale positive amounts down so they add up to $target (largest remainder).
     *
     * @param  array<int|string, int>  $amounts
     * @return array<int|string, int>
     */
    public static function distribute(array $amounts, int $target): array
    {
        $sum = array_sum($amounts);
        $result = [];
        $remainders = [];

        foreach ($amounts as $key => $amount) {
            $exact = $amount * $target;
            $result[$key] = intdiv($exact, $sum);
            $remainders[$key] = $exact % $sum;
        }

        arsort($remainders);

        foreach (array_keys($remainders) as $key) {
            if (array_sum($result) >= $target) {
                break;
            }

            $result[$key]++;
        }

        return $result;
    }
}
