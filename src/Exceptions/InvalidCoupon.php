<?php

namespace CashierCore\Exceptions;

use RuntimeException;

class InvalidCoupon extends RuntimeException
{
    public static function notRedeemable(string $code): static
    {
        return new static("The coupon [{$code}] does not exist or can no longer be redeemed.");
    }
}
