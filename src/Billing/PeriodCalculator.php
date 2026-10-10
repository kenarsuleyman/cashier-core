<?php

namespace CashierCore\Billing;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use CashierCore\Cashier;
use CashierCore\Enums\Interval;
use LogicException;

/**
 * Billing period boundaries.
 *
 * Boundary k is always computed from the anchor (anchor + k × interval), never
 * chained from the previous boundary, so month-end anchors do not drift:
 * Jan 31 → Feb 28 → Mar 31 → Apr 30. Calendar maths happens in the cashier
 * timezone; results are returned in UTC.
 */
final class PeriodCalculator
{
    /**
     * The k-th boundary after the anchor.
     */
    public static function boundary(CarbonInterface $anchor, Interval $interval, int $count, int $k): CarbonImmutable
    {
        $local = CarbonImmutable::instance($anchor)->setTimezone(Cashier::timezone());
        $steps = $count * $k;

        $date = match ($interval) {
            Interval::Day => $local->addDays($steps),
            Interval::Week => $local->addWeeks($steps),
            Interval::Month => $local->addMonthsNoOverflow($steps),
            Interval::Year => $local->addYearsNoOverflow($steps),
        };

        return $date->utc();
    }

    /**
     * The first boundary strictly after the given moment.
     */
    public static function nextBoundary(CarbonInterface $anchor, Interval $interval, int $count, CarbonInterface $after): CarbonImmutable
    {
        $k = max(1, self::estimate($anchor, $interval, $count, $after));

        // Step back if the estimate overshot, then forward to the first boundary after $after.
        while ($k > 1 && self::boundary($anchor, $interval, $count, $k - 1)->gt($after)) {
            $k--;
        }

        for ($i = 0; $i < 10000; $i++, $k++) {
            $boundary = self::boundary($anchor, $interval, $count, $k);

            if ($boundary->gt($after)) {
                return $boundary;
            }
        }

        throw new LogicException('Could not compute the next billing boundary.');
    }

    /**
     * Rough number of intervals between the anchor and a moment (used to avoid long loops).
     */
    private static function estimate(CarbonInterface $anchor, Interval $interval, int $count, CarbonInterface $after): int
    {
        $diff = match ($interval) {
            Interval::Day => $anchor->diffInDays($after),
            Interval::Week => $anchor->diffInWeeks($after),
            Interval::Month => $anchor->diffInMonths($after),
            Interval::Year => $anchor->diffInYears($after),
        };

        return (int) floor(max(0, $diff) / $count);
    }
}
