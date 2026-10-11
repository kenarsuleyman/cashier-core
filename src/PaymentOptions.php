<?php

namespace CashierCore;

use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\LineItem;
use CashierCore\Models\PaymentMethod;
use InvalidArgumentException;

/**
 * Options for charge(), pay(), checkoutCharge(), setupPaymentMethod() and subscription checkout().
 *
 *     $user->pay(5000, PaymentOptions::make()->card($card)->saveCard()->successUrl(route('thanks')));
 *
 * Plain arrays are still accepted everywhere; they are validated against the same keys, so a typo
 * ("sucess_url") fails loudly instead of being ignored.
 */
final class PaymentOptions
{
    /** @var array<string, string> option key => description */
    public const KEYS = [
        'card' => 'CardData for a 3D Secure payment with a new card',
        'payment_method' => 'stored PaymentMethod (model, id or token) for a 3D Secure payment',
        'save_card' => 'keep the card used for the payment',
        'success_url' => 'where the customer returns after a successful payment',
        'cancel_url' => 'where the customer returns after a failed or cancelled payment',
        'description' => 'payment description',
        'items' => 'list of LineItem (basket lines; must add up to the amount)',
        'category' => 'basket category when no items are given',
        'installments' => 'number of installments',
        'metadata' => 'array stored on the payment',
        'gateway' => 'gateway name, e.g. "iyzico" or "garanti:storeB"',
        'currency' => 'ISO currency code',
        'amount' => 'amount in minor units (setupPaymentMethod only)',
    ];

    private function __construct(private array $values = [])
    {
    }

    public static function make(): self
    {
        return new self;
    }

    /**
     * @throws InvalidArgumentException on an unknown option
     */
    public static function from(array|self $options): self
    {
        if ($options instanceof self) {
            return $options;
        }

        foreach (array_keys($options) as $key) {
            if (! array_key_exists($key, self::KEYS)) {
                throw new InvalidArgumentException(self::unknownKeyMessage((string) $key));
            }
        }

        return new self($options);
    }

    public function card(CardData $card): self
    {
        return $this->set('card', $card);
    }

    public function paymentMethod(PaymentMethod|int|string $paymentMethod): self
    {
        return $this->set('payment_method', $paymentMethod);
    }

    public function saveCard(bool $save = true): self
    {
        return $this->set('save_card', $save);
    }

    public function successUrl(string $url): self
    {
        return $this->set('success_url', $url);
    }

    public function cancelUrl(string $url): self
    {
        return $this->set('cancel_url', $url);
    }

    public function description(string $description): self
    {
        return $this->set('description', $description);
    }

    /**
     * @param  list<LineItem>  $items
     */
    public function items(array $items): self
    {
        return $this->set('items', $items);
    }

    public function category(string $category): self
    {
        return $this->set('category', $category);
    }

    public function installments(int $count): self
    {
        return $this->set('installments', $count);
    }

    public function metadata(array $metadata): self
    {
        return $this->set('metadata', $metadata);
    }

    public function gateway(string $gateway): self
    {
        return $this->set('gateway', $gateway);
    }

    public function currency(string $currency): self
    {
        return $this->set('currency', strtoupper($currency));
    }

    public function amount(int $amount): self
    {
        return $this->set('amount', $amount);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function toArray(): array
    {
        return $this->values;
    }

    private function set(string $key, mixed $value): self
    {
        $clone = clone $this;
        $clone->values[$key] = $value;

        return $clone;
    }

    private static function unknownKeyMessage(string $key): string
    {
        $closest = collect(array_keys(self::KEYS))
            ->sortBy(fn (string $known) => levenshtein($key, $known))
            ->first();

        return "Unknown payment option [{$key}]".(levenshtein($key, $closest) <= 3 ? ", did you mean [{$closest}]?" : '.')
            .' Valid options: '.implode(', ', array_keys(self::KEYS)).'.';
    }
}
