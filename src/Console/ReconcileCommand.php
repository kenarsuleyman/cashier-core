<?php

namespace CashierCore\Console;

use CashierCore\Billing\Reconciler;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'cashier:reconcile')]
class ReconcileCommand extends Command
{
    protected $signature = 'cashier:reconcile';

    protected $description = 'Look up charges whose outcome is unknown and finalize them';

    public function handle(Reconciler $reconciler): int
    {
        $this->components->info('Reconciled '.$reconciler->run().' payment(s).');

        return self::SUCCESS;
    }
}
