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

    /**
     * A plain array, e.g. for PendingAction::$state.
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(array $data): self
    {
        return new self(
            gateway: (string) $data['gateway'],
            customerReference: (string) $data['customerReference'],
            token: (string) $data['token'],
            brand: $data['brand'] ?? null,
            type: $data['type'] ?? null,
            lastFour: $data['lastFour'] ?? null,
            expiryMonth: isset($data['expiryMonth']) ? (int) $data['expiryMonth'] : null,
            expiryYear: isset($data['expiryYear']) ? (int) $data['expiryYear'] : null,
            bin: $data['bin'] ?? null,
            bankName: $data['bankName'] ?? null,
            alias: $data['alias'] ?? null,
            raw: $data['raw'] ?? [],
        );
    }
}
