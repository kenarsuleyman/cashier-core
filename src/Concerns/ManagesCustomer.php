<?php

namespace CashierCore\Concerns;

use Carbon\CarbonImmutable;
use CashierCore\Exceptions\InvalidCustomer;
use CashierCore\Gateway\Data\Address;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Models\Customer;
use Illuminate\Support\Str;

/**
 * Maps the billable model to what gateways need. Override the cashier*() methods
 * to map your own columns.
 */
trait ManagesCustomer
{
    public function cashierCustomers()
    {
        return $this->morphMany(Customer::class, 'billable');
    }

    /**
     * The billable's customer record at a gateway (created on first use).
     */
    public function cashierCustomer(?string $gateway = null): Customer
    {
        $gateway ??= config('cashier.gateway');

        return $this->cashierCustomers()->firstOrCreate(['gateway' => $gateway]);
    }

    public function cashierCustomerProfile(?string $gateway = null): CustomerProfile
    {
        $customer = $this->cashierCustomer($gateway);

        $profile = new CustomerProfile(
            billableKey: $this->getMorphClass().':'.$this->getKey(),
            gatewayReference: $customer->reference,
            firstName: (string) $this->cashierFirstName(),
            lastName: (string) $this->cashierLastName(),
            email: (string) $this->cashierEmail(),
            phone: $this->cashierPhone(),
            identityNumber: $this->cashierIdentityNumber(),
            billingAddress: $this->cashierBillingAddressObject(),
            ip: request()?->ip(),
            registeredAt: $this->created_at ? CarbonImmutable::instance($this->created_at) : null,
            shippingAddress: $this->cashierShippingAddress() ? Address::fromArray($this->cashierShippingAddress()) : null,
            customerId: $customer->id,
        );

        foreach (['firstName' => 'first name', 'lastName' => 'last name', 'email' => 'email'] as $property => $label) {
            if ($profile->{$property} === '') {
                throw InvalidCustomer::missingDetails($this, $label);
            }
        }

        return $profile;
    }

    /**
     * Customer details stored on invoices (receipts must not change when the user does).
     */
    public function cashierCustomerSnapshot(): array
    {
        return [
            'name' => trim($this->cashierFirstName().' '.$this->cashierLastName()),
            'email' => $this->cashierEmail(),
            'phone' => $this->cashierPhone(),
            'identity_number' => $this->cashierIdentityNumber(),
            'address' => $this->cashierBillingAddress(),
        ];
    }

    public function cashierFirstName(): ?string
    {
        if (isset($this->first_name)) {
            return $this->first_name;
        }

        $name = trim((string) ($this->name ?? ''));

        return Str::contains($name, ' ') ? Str::beforeLast($name, ' ') : ($name ?: null);
    }

    public function cashierLastName(): ?string
    {
        if (isset($this->last_name)) {
            return $this->last_name;
        }

        $name = trim((string) ($this->name ?? ''));

        return Str::contains($name, ' ') ? Str::afterLast($name, ' ') : ($name ?: null);
    }

    public function cashierEmail(): ?string
    {
        return $this->email ?? null;
    }

    /**
     * GSM number, e.g. "+905350000000".
     */
    public function cashierPhone(): ?string
    {
        return $this->phone ?? null;
    }

    /**
     * Turkish identity number (TCKN), required by some gateways.
     */
    public function cashierIdentityNumber(): ?string
    {
        return $this->identity_number ?? null;
    }

    /**
     * @return array{contactName?: string, address: string, city: string, country: string, zipCode?: string}
     */
    public function cashierBillingAddress(): array
    {
        return [
            'contactName' => trim($this->cashierFirstName().' '.$this->cashierLastName()),
            'address' => (string) ($this->address ?? ''),
            'city' => (string) ($this->city ?? ''),
            'country' => (string) ($this->country ?? 'Turkey'),
            'zipCode' => $this->zip_code ?? null,
        ];
    }

    public function cashierShippingAddress(): ?array
    {
        return null;
    }

    public function cashierPreferredCurrency(): string
    {
        return config('cashier.currency', 'TRY');
    }

    protected function cashierBillingAddressObject(): Address
    {
        return Address::fromArray($this->cashierBillingAddress());
    }
}
