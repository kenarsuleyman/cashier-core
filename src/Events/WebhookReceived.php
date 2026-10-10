<?php

namespace CashierCore\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Every incoming gateway webhook, after signature verification.
 */
class WebhookReceived
{
    use Dispatchable, SerializesModels;

    public function __construct(public string $gateway, public \CashierCore\Gateway\Data\WebhookEvent $event)
    {
    }
}
