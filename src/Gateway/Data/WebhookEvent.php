<?php

namespace CashierCore\Gateway\Data;

use CashierCore\Enums\WebhookType;

final readonly class WebhookEvent
{
    public function __construct(
        public WebhookType $type,
        public ?string $gatewayPaymentId = null,
        public ?string $idempotencyKey = null,
        public ?Money $amount = null,
        public array $raw = [],
    ) {
    }
}
