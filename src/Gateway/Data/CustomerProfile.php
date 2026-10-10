<?php

namespace CashierCore\Gateway\Data;

use Carbon\CarbonImmutable;

/**
 * Everything a gateway needs to know about the paying customer.
 */
final readonly class CustomerProfile
{
    public function __construct(
        /** Stable local identifier of the billable, e.g. "App\Models\User:5". */
        public string $billableKey,
        /** Gateway customer reference: iyzico cardUserKey, Sipay customer_number. */
        public ?string $gatewayReference,
        public string $firstName,
        public string $lastName,
        public string $email,
        public ?string $phone,
        public ?string $identityNumber,
        public Address $billingAddress,
        public ?string $ip = null,
        public ?CarbonImmutable $registeredAt = null,
        public ?Address $shippingAddress = null,
        /** Local cashier_customers id; an integer customer number for gateways that need one (Sipay). */
        public ?int $customerId = null,
    ) {
    }

    public function withGatewayReference(?string $reference): self
    {
        return new self(
            $this->billableKey, $reference, $this->firstName, $this->lastName, $this->email, $this->phone,
            $this->identityNumber, $this->billingAddress, $this->ip, $this->registeredAt, $this->shippingAddress,
            $this->customerId,
        );
    }

    public function toArray(): array
    {
        return [
            'billable_key' => $this->billableKey,
            'gateway_reference' => $this->gatewayReference,
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'email' => $this->email,
            'phone' => $this->phone,
            'identity_number' => $this->identityNumber,
            'billing_address' => (array) $this->billingAddress,
            'shipping_address' => $this->shippingAddress ? (array) $this->shippingAddress : null,
            'ip' => $this->ip,
            'registered_at' => $this->registeredAt?->toIso8601String(),
            'customer_id' => $this->customerId,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            billableKey: $data['billable_key'],
            gatewayReference: $data['gateway_reference'] ?? null,
            firstName: $data['first_name'],
            lastName: $data['last_name'],
            email: $data['email'],
            phone: $data['phone'] ?? null,
            identityNumber: $data['identity_number'] ?? null,
            billingAddress: new Address(...$data['billing_address']),
            ip: $data['ip'] ?? null,
            registeredAt: isset($data['registered_at']) ? CarbonImmutable::parse($data['registered_at']) : null,
            shippingAddress: isset($data['shipping_address']) ? new Address(...$data['shipping_address']) : null,
            customerId: $data['customer_id'] ?? null,
        );
    }

    public function fullName(): string
    {
        return trim($this->firstName.' '.$this->lastName);
    }
}
