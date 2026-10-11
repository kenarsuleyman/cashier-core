<?php

namespace CashierCore\Contracts;

use CashierCore\Gateway\Data\HealthCheck;

/**
 * Optional: a gateway that can check its configuration and reach its API (cashier:doctor).
 */
interface ChecksHealth
{
    /**
     * @return list<HealthCheck>
     */
    public function healthCheck(): array;
}
