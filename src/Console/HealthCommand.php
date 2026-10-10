<?php

namespace CashierCore\Console;

use CashierCore\Cashier;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Models\Payment;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Checks that billing is running. Fails (exit 1) when something needs attention,
 * so it can drive monitoring: Schedule::command('cashier:health')->hourly()->emailOutputOnFailure(...).
 */
#[AsCommand(name: 'cashier:health')]
class HealthCommand extends Command
{
    protected $signature = 'cashier:health {--max-delay=60 : Minutes a renewal may be overdue}';

    protected $description = 'Check that the billing run is working: last run, overdue renewals, stuck payments';

    public function handle(): int
    {
        $problems = [];
        $maxDelay = (int) $this->option('max-delay');

        $lastRun = cache()->get('cashier:last_billing_run');

        if (! $lastRun) {
            $problems[] = 'cashier:bill has never run (or the cache was cleared). Schedule it every few minutes.';
        } elseif (Carbon::parse($lastRun)->lt(now()->subMinutes($maxDelay))) {
            $problems[] = "cashier:bill last ran {$lastRun}. Is the scheduler (cron) running?";
        }

        $model = Cashier::$subscriptionModel;
        $overdue = $model::query()
            ->whereIn('status', [SubscriptionStatus::Active, SubscriptionStatus::Trialing])
            ->where('current_period_end', '<', now()->subMinutes($maxDelay))
            ->count();

        if ($overdue > 0) {
            $problems[] = "{$overdue} subscription(s) are overdue for renewal by more than {$maxDelay} minutes.";
        }

        $stuck = Payment::query()
            ->where('status', PaymentStatus::Processing)
            ->where('created_at', '<', now()->subHour())
            ->count();

        if ($stuck > 0) {
            $problems[] = "{$stuck} payment(s) have had an unknown outcome for over an hour; check them at the gateway.";
        }

        if ($problems === []) {
            $this->components->info('Billing is healthy (last run '.$lastRun.').');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->components->error($problem);
        }

        return self::FAILURE;
    }
}
