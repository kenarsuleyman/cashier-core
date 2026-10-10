<?php

namespace CashierCore\Billing;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Retry schedule for failed renewal payments, relative to the first failure.
 */
final class DunningPolicy
{
    /**
     * @return list<int>
     */
    public static function retryDays(): array
    {
        return array_values(array_map('intval', config('cashier.dunning.retry_days', [1, 3, 5])));
    }

    /**
     * When to retry after $failures failed attempts, or null when retries are exhausted.
     */
    public static function nextAttemptAt(int $failures, CarbonInterface $firstFailureAt): ?Carbon
    {
        $days = self::retryDays();

        if ($failures < 1 || $failures > count($days)) {
            return null;
        }

        return Carbon::instance($firstFailureAt)->addDays($days[$failures - 1]);
    }

    /**
     * The moment after which the final action applies, whatever happened (no card, action required...).
     */
    public static function deadline(CarbonInterface $firstFailureAt): Carbon
    {
        $days = self::retryDays();

        return Carbon::instance($firstFailureAt)->addDays(($days === [] ? 0 : max($days)) + 1);
    }

    public static function finalAction(): string
    {
        return config('cashier.dunning.final_action', 'cancel');
    }
}
