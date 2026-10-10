<?php

namespace CashierCore\Exceptions;

use RuntimeException;

class InvalidCustomer extends RuntimeException
{
    public static function missingDetails($billable, string $field): static
    {
        return new static(class_basename($billable)." is missing the [{$field}] required by the payment gateway.");
    }

    public static function noPaymentMethod($billable): static
    {
        return new static(class_basename($billable).' has no payment method to charge.');
    }
}
