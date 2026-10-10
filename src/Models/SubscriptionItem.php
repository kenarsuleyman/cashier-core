<?php

namespace CashierCore\Models;

use CashierCore\Cashier;
use Illuminate\Database\Eloquent\Model;

/**
 * A price on a subscription, with a quantity and the unit amount locked in at subscribe/swap time.
 *
 * @property int $id
 * @property string $price
 * @property string $product
 * @property int $quantity
 * @property int $unit_amount
 */
class SubscriptionItem extends Model
{
    protected $guarded = [];

    protected $casts = [
        'quantity' => 'integer',
        'unit_amount' => 'integer',
        'metadata' => 'array',
    ];

    public function subscription()
    {
        return $this->belongsTo(Cashier::$subscriptionModel);
    }

    public function incrementQuantity(int $count = 1): static
    {
        $this->subscription->incrementQuantity($count, $this->price);

        return $this->refresh();
    }

    public function decrementQuantity(int $count = 1): static
    {
        $this->subscription->decrementQuantity($count, $this->price);

        return $this->refresh();
    }

    public function updateQuantity(int $quantity): static
    {
        $this->subscription->updateQuantity($quantity, $this->price);

        return $this->refresh();
    }

    public function swap(string $price, array $options = []): static
    {
        $prices = $this->subscription->items->mapWithKeys(fn ($item) => [$item->price => $item->quantity])->all();
        $quantity = $prices[$this->price];
        unset($prices[$this->price]);
        $prices[$price] = $options['quantity'] ?? $quantity;

        $this->subscription->swap($prices);

        return $this->subscription->items()->where('price', $price)->firstOrFail();
    }

    public function total(): string
    {
        return Cashier::formatAmount($this->unit_amount * $this->quantity, $this->subscription->currency);
    }
}
