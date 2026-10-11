<?php

namespace CashierCore\Listeners;

use CashierCore\Events\GatewayCalled;
use Illuminate\Support\Facades\Log;

/**
 * Logs every gateway call to the channel in config('cashier.logger').
 */
class LogGatewayCall
{
    public function handle(GatewayCalled $event): void
    {
        $channel = config('cashier.logger');

        if (! $channel) {
            return;
        }

        Log::channel($channel)->{$event->failed() ? 'warning' : 'info'}("{$event->gateway} {$event->method} {$event->endpoint}", [
            'status' => $event->status,
            'duration_ms' => round($event->durationMs),
            'error' => $event->error,
            'request' => $event->request,
            'response' => $event->response,
        ]);
    }
}
