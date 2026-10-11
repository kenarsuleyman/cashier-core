<?php

namespace CashierCore\Exceptions;

use RuntimeException;

class GatewayMisconfigured extends RuntimeException
{
    public static function noDefault(): static
    {
        return new static('No default payment gateway configured. Set CASHIER_GATEWAY (e.g. "iyzico" or "sipay").');
    }

    public static function unknown(string $gateway): static
    {
        return new static("Payment gateway [{$gateway}] is not registered. Install its driver package or call Cashier::extend().");
    }

    public static function unknownConnection(string $gateway, string $connection): static
    {
        return new static("Payment gateway [{$gateway}] has no connection [{$connection}]. Add it to the driver's \"connections\" config.");
    }

    public static function invalid(string $gateway, string $problem): static
    {
        return new static("Payment gateway [{$gateway}] is misconfigured: {$problem}");
    }
}
