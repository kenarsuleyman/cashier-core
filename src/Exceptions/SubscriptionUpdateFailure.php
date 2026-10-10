<?php

namespace CashierCore\Exceptions;

use CashierCore\Models\Subscription;
use RuntimeException;

class SubscriptionUpdateFailure extends RuntimeException
{
    public static function incompleteSubscription(Subscription $subscription): static
    {
        return new static("Subscription [{$subscription->id}] cannot be updated while its first payment is incomplete.");
    }

    public static function cannotResume(Subscription $subscription): static
    {
        return new static("Subscription [{$subscription->id}] can only be resumed while it is on its grace period.");
    }

    public static function ended(Subscription $subscription): static
    {
        return new static("Subscription [{$subscription->id}] has ended and can no longer be updated.");
    }

    public static function duplicatePrice(Subscription $subscription, string $price): static
    {
        return new static("Subscription [{$subscription->id}] already has price [{$price}].");
    }

    public static function cannotDeleteLastPrice(Subscription $subscription): static
    {
        return new static("Subscription [{$subscription->id}] must keep at least one price; cancel it instead.");
    }

    public static function mismatchedPrices(string $reason): static
    {
        return new static("All prices of a subscription must share currency and interval: {$reason}.");
    }

    public static function multiplePrices(Subscription $subscription): static
    {
        return new static("Subscription [{$subscription->id}] has multiple prices; pass the price to update.");
    }

    public static function notPaused(Subscription $subscription): static
    {
        return new static("Subscription [{$subscription->id}] is not paused.");
    }
}
