<?php

namespace CashierCore\Events;

use CashierCore\Models\Payment;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * The gateway reported a chargeback.
 */
class ChargebackReceived
{
    use Dispatchable, SerializesModels;

    public function __construct(public string $gateway, public \CashierCore\Gateway\Data\WebhookEvent $event, public ?Payment $payment = null)
    {
    }
}
