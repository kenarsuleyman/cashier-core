<?php

namespace CashierCore\Billing;

use Carbon\CarbonInterface;

/**
 * Time-based proration in integer minor units.
 */
final class ProrationCalculator
{
    /**
     * The share of an amount for the time remaining in [start, end) after $at,
     * rounded half up (away from zero). Each line is rounded on its own.
     */
    public static function prorate(int $amount, CarbonInterface $start, CarbonInterface $end, CarbonInterface $at): int
    {
        $total = $end->getTimestamp() - $start->getTimestamp();

        if ($total <= 0 || $amount === 0) {
            return 0;
        }

        $remaining = max(0, min($total, $end->getTimestamp() - $at->getTimestamp()));

        $value = intdiv(2 * abs($amount) * $remaining + $total, 2 * $total);

        return $amount < 0 ? -$value : $value;
    }
}
