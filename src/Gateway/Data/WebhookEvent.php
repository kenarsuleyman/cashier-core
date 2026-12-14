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
        /**
         * The card stored during the payment, for gateways that only report it in the webhook
         * (PayTR). Attached even when the callback already completed the payment.
         */
        public ?CardToken $savedCard = null,
        /** For refund events: the gateway's refund id, when it has one. */
        public ?string $gatewayRefundId = null,
    ) {
    }
}
