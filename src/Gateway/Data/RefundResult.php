<?php

namespace CashierCore\Gateway\Data;

final readonly class RefundResult
{
    public function __construct(
        public bool $succeeded,
        public Money $amount,
        public ?string $gatewayRefundId = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        public array $raw = [],
    ) {
    }
}
