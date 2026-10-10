<?php

namespace CashierCore\Gateway\Data;

/**
 * What the engine stored about an on-session payment, handed back to the gateway in the callback.
 */
final readonly class PendingPaymentContext
{
    public function __construct(
        public string $paymentId,
        public string $idempotencyKey,
        public Money $amount,
        public ?string $gatewayReference,
        public CustomerProfile $customer,
        public bool $saveCard = false,
        public array $metadata = [],
    ) {
    }
}
