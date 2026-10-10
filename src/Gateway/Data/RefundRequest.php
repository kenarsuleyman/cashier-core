<?php

namespace CashierCore\Gateway\Data;

final readonly class RefundRequest
{
    public function __construct(
        public string $gatewayPaymentId,
        /** Idempotency key of the original payment (Sipay refunds by invoice_id). */
        public string $paymentIdempotencyKey,
        public Money $amount,
        public string $idempotencyKey,
        public ?string $reason = null,
    ) {
    }
}
