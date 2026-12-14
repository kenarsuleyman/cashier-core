<?php

namespace CashierCore\Gateway\Data;

/**
 * The gateway's answer to a refund.
 *
 * Some gateways settle refunds later: they accept the request and report the
 * outcome through a webhook or a lookup. Those answer pending (succeeded is false).
 * The engine keeps such a refund pending, counts it against the refundable amount
 * and settles it from the webhook or the reconciler (Contracts\ReconcilesRefunds).
 */
final readonly class RefundResult
{
    public function __construct(
        public bool $succeeded,
        public Money $amount,
        public ?string $gatewayRefundId = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        public array $raw = [],
        public bool $pending = false,
    ) {
    }

    public static function succeeded(Money $amount, ?string $gatewayRefundId = null, array $raw = []): self
    {
        return new self(true, $amount, $gatewayRefundId, raw: $raw);
    }

    /**
     * Accepted by the gateway; the outcome comes later.
     */
    public static function pending(Money $amount, ?string $gatewayRefundId = null, array $raw = []): self
    {
        return new self(false, $amount, $gatewayRefundId, raw: $raw, pending: true);
    }

    public static function failed(Money $amount, ?string $code, ?string $message, ?string $gatewayRefundId = null, array $raw = []): self
    {
        return new self(false, $amount, $gatewayRefundId, $code, $message, $raw);
    }

    public function isFailed(): bool
    {
        return ! $this->succeeded && ! $this->pending;
    }
}
