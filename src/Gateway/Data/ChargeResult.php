<?php

namespace CashierCore\Gateway\Data;

use CashierCore\Enums\ChargeStatus;
use CashierCore\Enums\DeclineType;

final readonly class ChargeResult
{
    public function __construct(
        public ChargeStatus $status,
        public string $idempotencyKey,
        public ?string $gatewayPaymentId = null,
        public ?Money $charged = null,
        /** The card stored as part of this payment, if any. */
        public ?CardToken $savedCard = null,
        public ?string $failureCode = null,
        public ?string $failureMessage = null,
        public ?DeclineType $declineType = null,
        public array $raw = [],
    ) {
    }

    public static function succeeded(string $key, ?string $gatewayPaymentId, ?Money $charged, ?CardToken $savedCard = null, array $raw = []): self
    {
        return new self(ChargeStatus::Succeeded, $key, $gatewayPaymentId, $charged, $savedCard, raw: $raw);
    }

    public static function failed(string $key, ?string $code, ?string $message, DeclineType $declineType = DeclineType::Soft, ?string $gatewayPaymentId = null, array $raw = []): self
    {
        return new self(ChargeStatus::Failed, $key, $gatewayPaymentId, null, null, $code, $message, $declineType, $raw);
    }

    public static function requiresAction(string $key, ?string $code = null, ?string $message = null, array $raw = []): self
    {
        return new self(ChargeStatus::RequiresAction, $key, null, null, null, $code, $message, DeclineType::Authentication, $raw);
    }

    public static function unknown(string $key, ?string $message = null, array $raw = []): self
    {
        return new self(ChargeStatus::Unknown, $key, failureMessage: $message, raw: $raw);
    }

    public function successful(): bool
    {
        return $this->status === ChargeStatus::Succeeded;
    }
}
