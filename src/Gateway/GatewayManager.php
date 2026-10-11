<?php

namespace CashierCore\Gateway;

use CashierCore\Contracts\Gateway;
use CashierCore\Exceptions\GatewayMisconfigured;
use Illuminate\Support\Manager;

/**
 * Resolves gateway drivers registered with Cashier::extend().
 *
 * A name may carry a connection: "garanti:storeB" resolves the "garanti" driver with
 * connection "storeB" (the factory receives it as its second argument), so one app can
 * bill through several merchant accounts of the same gateway.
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
     * Names of the registered drivers.
     *
     * @return list<string>
     */
    public function registered(): array
    {
        return array_keys($this->customCreators);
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
        [$name, $connection] = static::parse($driver);

        if (! isset($this->customCreators[$name])) {
            throw GatewayMisconfigured::unknown($name);
        }

        return $this->customCreators[$name]($this->container, $connection);
    }

    /**
     * @return array{0: string, 1: string|null} driver name and connection
     */
    public static function parse(string $name): array
    {
        $parts = explode(':', $name, 2);

        return [$parts[0], isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null];
    }
}
