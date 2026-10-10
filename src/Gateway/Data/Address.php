<?php

namespace CashierCore\Gateway\Data;

final readonly class Address
{
    public function __construct(
        public string $contactName,
        public string $line1,
        public string $city,
        public string $country,
        public ?string $zipCode = null,
        public ?string $district = null,
        public ?string $line2 = null,
    ) {
    }

    public static function fromArray(array $address): self
    {
        return new self(
            contactName: (string) ($address['contactName'] ?? $address['contact_name'] ?? ''),
            line1: (string) ($address['address'] ?? $address['line1'] ?? ''),
            city: (string) ($address['city'] ?? ''),
            country: (string) ($address['country'] ?? ''),
            zipCode: $address['zipCode'] ?? $address['zip_code'] ?? null,
            district: $address['district'] ?? null,
            line2: $address['line2'] ?? null,
        );
    }
}
