<?php

namespace CashierCore\Console;

use CashierCore\Billing\BillingRunner;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * The billing run. Schedule it every few minutes:
 *
 *   Schedule::command('cashier:bill')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
 */
#[AsCommand(name: 'cashier:bill')]
class BillCommand extends Command
{
    protected $signature = 'cashier:bill';

    protected $description = 'Renew subscriptions, collect due invoices, reconcile unknown charges and apply dunning';

    public function handle(BillingRunner $runner): int
    {
        $stats = $runner->run();

        $this->components->info(sprintf(
            'Advanced %d, collected %d, reconciled %d, refunds settled %d, expired %d, resumed %d, dunning finalized %d (%d errors).',
            $stats['advanced'], $stats['collected'], $stats['reconciled'], $stats['refunds_settled'], $stats['expired'], $stats['resumed'], $stats['finalized'], $stats['errors'],
        ));

        cache()->forever('cashier:last_billing_run', now()->toIso8601String());

        return $stats['errors'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
