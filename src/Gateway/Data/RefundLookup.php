<?php

namespace CashierCore\Gateway\Data;

/**
 * A pending refund to look up at the gateway (Contracts\ReconcilesRefunds).
 *
 * Gateways that only report a payment's refunded total can compare it with
 * $settledAmount: the refunds of this payment already settled before this one.
 * Pending refunds are settled oldest first.
 */
final readonly class RefundLookup
{
    public function __construct(
        public string $gatewayPaymentId,
        public string $paymentIdempotencyKey,
        public Money $amount,
        public string $idempotencyKey,
        public ?string $gatewayRefundId,
        public Money $settledAmount,
    ) {
    }
}
