<?php

namespace CashierCore\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A driver called its gateway's API. Drivers dispatch this from their HTTP clients with card
 * data and secrets already masked; set CASHIER_LOGGER to a log channel to log every call.
 */
class GatewayCalled
{
    use Dispatchable;

    public function __construct(
        /** Driver (and connection) name, e.g. "iyzico" or "garanti:storeB". */
        public string $gateway,
        public string $method,
        public string $endpoint,
        /** Masked request body. */
        public array $request,
        /** Decoded (masked) response body, or the raw body when it was not JSON. */
        public array|string|null $response,
        public ?int $status,
        public float $durationMs,
        /** Transport failure (connection error, timeout), if any. */
        public ?string $error = null,
    ) {
    }

    public function failed(): bool
    {
        return $this->error !== null || $this->status === null || $this->status >= 500;
    }
}
