<?php

namespace CashierCore;

use CashierCore\Billing\PaymentProcessor;
use CashierCore\Exceptions\InvalidCustomer;
use CashierCore\Gateway\Data\Address;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\Money;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A one-off payment by someone without an account. Start it with Checkout::guest().
 *
 *     return Checkout::guest(['name' => 'Ayşe Demir', 'email' => 'ayse@example.com', ...])
 *         ->pay(94900, ['success_url' => route('thanks'), 'metadata' => ['order_id' => $order->id]]);
 *
 * The details are stored on the payment only. A guest has no stored cards.
 */
final class GuestCheckout
{
    /** @var list<string> the same names the Billable trait reads from a model */
    public const DETAILS = [
        'name', 'first_name', 'last_name', 'email', 'phone', 'identity_number',
        'address', 'city', 'country', 'zip_code', 'shipping_address',
    ];

    private CustomerProfile $customer;

    /**
     * @param  array<string, mixed>  $details  see DETAILS; shipping_address is an array like cashierShippingAddress()
     */
    public function __construct(array $details)
    {
        if ($unknown = array_diff(array_keys($details), self::DETAILS)) {
            throw new InvalidArgumentException('Unknown guest detail ['.implode(', ', $unknown).']. Valid details: '.implode(', ', self::DETAILS).'.');
        }

        $name = trim((string) ($details['name'] ?? ''));
        $first = trim((string) ($details['first_name'] ?? (Str::contains($name, ' ') ? Str::beforeLast($name, ' ') : $name)));
        $last = trim((string) ($details['last_name'] ?? (Str::contains($name, ' ') ? Str::afterLast($name, ' ') : $name)));
        $email = trim((string) ($details['email'] ?? ''));

        foreach (['first name' => $first, 'last name' => $last, 'email' => $email] as $label => $value) {
            if ($value === '') {
                throw InvalidCustomer::missingDetails('Guest', $label);
            }
        }

        $this->customer = new CustomerProfile(
            billableKey: 'guest:'.strtolower((string) Str::ulid()),
            gatewayReference: null,
            firstName: $first,
            lastName: $last,
            email: $email,
            phone: $details['phone'] ?? null,
            identityNumber: $details['identity_number'] ?? null,
            billingAddress: Address::fromArray([
                'contactName' => "{$first} {$last}",
                'address' => $details['address'] ?? '',
                'city' => $details['city'] ?? '',
                'country' => $details['country'] ?? 'Turkey',
                'zipCode' => $details['zip_code'] ?? null,
            ]),
            ip: request()?->ip(),
            shippingAddress: isset($details['shipping_address']) ? Address::fromArray($details['shipping_address']) : null,
        );
    }

    /**
     * Pay with a card through 3D Secure, or on the gateway's hosted page when no card is given.
     * Return the Checkout from your controller.
     *
     * @param  int  $amount  minor units
     */
    public function pay(int $amount, array|PaymentOptions $options = []): Checkout
    {
        $options = PaymentOptions::from($options)->toArray();

        // A stored card always belongs to a customer: never let a guest pay with one.
        if (isset($options['payment_method'])) {
            throw new InvalidArgumentException('A guest cannot pay with a stored card; pass a card, or neither for the hosted page.');
        }

        if ($options['save_card'] ?? false) {
            throw new InvalidArgumentException('A guest\'s card cannot be saved: stored cards need a model with the Billable trait.');
        }

        return app(PaymentProcessor::class)->beginOnSession(
            $this->customer,
            new Money($amount, $options['currency'] ?? config('cashier.currency', 'TRY')),
            $options['card'] ?? null,
            $options,
        );
    }
}
