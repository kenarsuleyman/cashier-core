<?php

namespace CashierCore\Prices;

use CashierCore\Enums\Interval;
use CashierCore\Gateway\Data\Money;
use InvalidArgumentException;

/**
 * A recurring (or one-off) price, defined in config/cashier-prices.php.
 */
final readonly class Price
{
    public function __construct(
        public string $id,
        public string $product,
        public string $name,
        /** Unit amount in minor units. */
        public int $amount,
        public string $currency,
        public ?Interval $interval = Interval::Month,
        public int $intervalCount = 1,
        public int $trialDays = 0,
        /** Tax rate included in the amount (e.g. 20 for 20% KDV); used for receipt breakdowns only. */
        public ?float $taxRate = null,
        public bool $active = true,
    ) {
        if ($amount < 0) {
            throw new InvalidArgumentException("Price [{$id}] amount must not be negative.");
        }

        if ($intervalCount < 1) {
            throw new InvalidArgumentException("Price [{$id}] interval count must be at least 1.");
        }
    }

    public static function fromArray(string $id, array $price): self
    {
        $interval = array_key_exists('interval', $price) ? $price['interval'] : 'month';

        return new self(
            id: $id,
            product: (string) ($price['product'] ?? $id),
            name: (string) ($price['name'] ?? $id),
            amount: (int) $price['amount'],
            currency: strtoupper((string) ($price['currency'] ?? config('cashier.currency', 'TRY'))),
            interval: $interval === null ? null : ($interval instanceof Interval ? $interval : Interval::from($interval)),
            intervalCount: (int) ($price['interval_count'] ?? 1),
            trialDays: (int) ($price['trial_days'] ?? 0),
            taxRate: isset($price['tax_rate']) ? (float) $price['tax_rate'] : null,
            active: (bool) ($price['active'] ?? true),
        );
    }

    public function money(int $quantity = 1): Money
    {
        return new Money($this->amount * $quantity, $this->currency);
    }

    public function recurring(): bool
    {
        return $this->interval !== null;
    }
}
