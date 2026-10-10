<?php

namespace CashierCore\Gateway\Data;

final readonly class Capabilities
{
    /**
     * @param  list<string>  $currencies
     */
    public function __construct(
        public bool $saveCardWithoutCharge = true,
        public bool $hostedCheckout = false,
        /** Whether a hosted page returns a reusable card token (required to start subscriptions there). */
        public bool $hostedCheckoutReturnsToken = false,
        public bool $partialRefunds = true,
        /** Whether the gateway itself rejects a reused idempotency key. */
        public bool $idempotentCharges = false,
        public bool $lookupByIdempotencyKey = true,
        public bool $signedWebhooks = false,
        public int $refundCooldownSeconds = 0,
        public array $currencies = ['TRY'],
        /** Smallest chargeable amount in minor units. */
        public int $minimumCharge = 100,
    ) {
    }
}
