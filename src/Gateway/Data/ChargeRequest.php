<?php

namespace CashierCore\Gateway\Data;

/**
 * An off-session charge of a stored card.
 */
final readonly class ChargeRequest
{
    /**
     * @param  list<LineItem>  $items
     */
    public function __construct(
        public Money $amount,
        public CardToken $card,
        public CustomerProfile $customer,
        /** Unique per attempt. Gateways use it as conversation / invoice id and to look the payment up. */
        public string $idempotencyKey,
        public array $items,
        public string $description,
        public ?string $orderReference = null,
        public bool $recurring = true,
        public int $installments = 1,
        public array $metadata = [],
    ) {
    }
}
