<?php

namespace CashierCore\Gateway\Data;

/**
 * A charge that needs the customer present: 3D Secure or a hosted payment page.
 */
final readonly class OnSessionChargeRequest
{
    /**
     * @param  CardData|CardToken|null  $source  Raw card, stored card, or null for the gateway's hosted page.
     * @param  list<LineItem>  $items
     */
    public function __construct(
        public Money $amount,
        public CustomerProfile $customer,
        public string $idempotencyKey,
        public array $items,
        public CardData|CardToken|null $source,
        public bool $saveCard,
        /** Where the gateway must send the customer (POST) after the payment. */
        public string $returnUrl,
        public string $description,
        public bool $recurring = false,
        public int $installments = 1,
        public array $metadata = [],
    ) {
    }
}
