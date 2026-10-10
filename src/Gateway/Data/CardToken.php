<?php

namespace CashierCore\Gateway\Data;

/**
 * A card stored at the gateway.
 */
final readonly class CardToken
{
    public function __construct(
        public string $gateway,
        /** Gateway customer reference the card belongs to (iyzico cardUserKey, Sipay customer_number). */
        public string $customerReference,
        public string $token,
        public ?string $brand = null,
        /** credit, debit or prepaid. */
        public ?string $type = null,
        public ?string $lastFour = null,
        public ?int $expiryMonth = null,
        public ?int $expiryYear = null,
        public ?string $bin = null,
        public ?string $bankName = null,
        public ?string $alias = null,
        public array $raw = [],
    ) {
    }
}
