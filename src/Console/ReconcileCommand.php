<?php

namespace CashierCore\Console;

use CashierCore\Billing\Reconciler;
use CashierCore\Billing\RefundSettler;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'cashier:reconcile')]
class ReconcileCommand extends Command
{
    protected $signature = 'cashier:reconcile';

    protected $description = 'Look up charges whose outcome is unknown and refunds still pending, and settle them';

    public function handle(Reconciler $reconciler, RefundSettler $refunds): int
    {
        $this->components->info('Reconciled '.$reconciler->run().' payment(s).');
        $this->components->info('Settled '.$refunds->reconcile().' pending refund(s).');

        return self::SUCCESS;
    }
}
