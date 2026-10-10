<?php

namespace CashierCore\Gateway;

use CashierCore\Contracts\Gateway;
use CashierCore\Exceptions\GatewayMisconfigured;
use Illuminate\Support\Manager;

/**
 * Resolves gateway drivers registered with Cashier::extend().
 *
 * @method Gateway driver(string|null $driver = null)
 */
class GatewayManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return $this->config->get('cashier.gateway')
            ?? throw GatewayMisconfigured::noDefault();
    }

    /**
     * Forget resolved driver instances (used when faking in tests).
     */
    public function forgetDrivers(): static
    {
        $this->drivers = [];

        return $this;
    }

    protected function createDriver($driver)
    {
        if (! isset($this->customCreators[$driver])) {
            throw GatewayMisconfigured::unknown($driver);
        }

        return parent::createDriver($driver);
    }
}
