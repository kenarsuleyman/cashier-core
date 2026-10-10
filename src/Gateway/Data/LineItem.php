<?php

namespace CashierCore\Gateway\Data;

/**
 * A basket line sent to the gateway. The amount is the line total and always positive;
 * the sum of all lines equals the charged amount.
 */
final readonly class LineItem
{
    public function __construct(
        public string $id,
        public string $name,
        public Money $amount,
        public int $quantity = 1,
        public string $category = 'Subscription',
        public bool $physical = false,
    ) {
    }
}
