<?php

namespace CashierCore\Exceptions;

use RuntimeException;

class InvalidSignature extends RuntimeException
{
    public static function webhook(string $gateway): static
    {
        return new static("The {$gateway} webhook signature could not be verified.");
    }

    public static function callback(string $gateway): static
    {
        return new static("The {$gateway} callback signature could not be verified.");
    }

    public static function response(string $gateway, string $endpoint): static
    {
        return new static("The {$gateway} response signature from [{$endpoint}] could not be verified.");
    }
}
