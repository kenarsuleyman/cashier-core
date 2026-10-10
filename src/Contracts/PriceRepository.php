<?php

namespace CashierCore\Contracts;

use CashierCore\Prices\Price;

interface PriceRepository
{
    public function find(string $id): ?Price;

    /**
     * @return array<string, Price>
     */
    public function all(): array;
}
