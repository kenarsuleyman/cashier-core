<?php

namespace CashierCore\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A gateway webhook updated a payment.
 */
class WebhookHandled
{
    use Dispatchable, SerializesModels;

    public function __construct(public string $gateway, public \CashierCore\Gateway\Data\WebhookEvent $event)
    {
    }
}
