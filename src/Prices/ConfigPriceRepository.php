<?php

namespace CashierCore\Prices;

use CashierCore\Contracts\PriceRepository;

/**
 * Prices defined in config/cashier-prices.php, optionally extended at runtime with Cashier::prices().
 */
class ConfigPriceRepository implements PriceRepository
{
    /** @var array<string, Price>|null */
    protected ?array $prices = null;

    /** @var array<string, array> */
    protected array $registered = [];

    public function register(array $prices): void
    {
        $this->registered = array_merge($this->registered, $prices);
        $this->prices = null;
    }

    public function find(string $id): ?Price
    {
        return $this->all()[$id] ?? null;
    }

    public function all(): array
    {
        if ($this->prices !== null) {
            return $this->prices;
        }

        $this->prices = [];

        foreach (array_merge(config('cashier-prices', []), $this->registered) as $id => $price) {
            $this->prices[$id] = $price instanceof Price ? $price : Price::fromArray($id, $price);
        }

        return $this->prices;
    }
}
