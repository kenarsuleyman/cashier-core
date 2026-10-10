<?php

namespace CashierCore\Gateway\Data;

final readonly class PaymentLookup
{
    public function __construct(
        public ?string $idempotencyKey = null,
        public ?string $gatewayPaymentId = null,
        public ?Money $expectedAmount = null,
    ) {
    }

    public static function byIdempotencyKey(string $key, ?Money $expectedAmount = null): self
    {
        return new self($key, null, $expectedAmount);
    }

    public static function byGatewayPaymentId(string $id): self
    {
        return new self(null, $id);
    }
}
