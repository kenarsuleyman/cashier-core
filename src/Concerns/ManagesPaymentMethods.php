<?php

namespace CashierCore\Concerns;

use CashierCore\Cashier;
use CashierCore\Checkout;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Models\PaymentMethod;
use CashierCore\PaymentOptions;
use Illuminate\Support\Facades\DB;

trait ManagesPaymentMethods
{
    public function paymentMethods()
    {
        return $this->morphMany(PaymentMethod::class, 'billable')->orderByDesc('is_default')->orderByDesc('id');
    }

    /**
     * Store a card at the gateway without charging it.
     *
     * Sending raw card data from your server puts you in PCI DSS scope (SAQ D);
     * prefer saving the card with the first 3DS / hosted payment.
     */
    public function addPaymentMethod(CardData $card, bool $default = true, ?string $gateway = null): PaymentMethod
    {
        $gateway ??= config('cashier.gateway');

        $token = Cashier::gateway($gateway)->saveCard($this->cashierCustomerProfile($gateway), $card);

        return $this->registerPaymentMethod($token, $default);
    }

    /**
     * Record a card the gateway stored (e.g. during a payment).
     */
    public function registerPaymentMethod(CardToken $token, ?bool $default = null): PaymentMethod
    {
        return DB::transaction(function () use ($token, $default) {
            $customer = $this->cashierCustomer($token->gateway);

            if ($customer->reference !== $token->customerReference) {
                $customer->forceFill(['reference' => $token->customerReference])->save();
            }

            $method = $this->paymentMethods()->updateOrCreate(
                ['gateway' => $token->gateway, 'token' => $token->token],
                [
                    'customer_id' => $customer->id,
                    'brand' => $token->brand,
                    'type' => $token->type,
                    'last_four' => $token->lastFour,
                    'exp_month' => $token->expiryMonth,
                    'exp_year' => $token->expiryYear,
                    'bin' => $token->bin,
                    'bank' => $token->bankName,
                    'alias' => $token->alias,
                ],
            );

            if ($default ?? ! $this->hasDefaultPaymentMethod()) {
                $this->updateDefaultPaymentMethod($method);
            }

            return $method;
        });
    }

    public function hasPaymentMethod(): bool
    {
        return $this->paymentMethods()->exists();
    }

    public function findPaymentMethod(PaymentMethod|int|string $paymentMethod): ?PaymentMethod
    {
        if ($paymentMethod instanceof PaymentMethod) {
            return $paymentMethod;
        }

        return $this->paymentMethods()->where('id', $paymentMethod)->orWhere(function ($query) use ($paymentMethod) {
            $query->where('token', $paymentMethod)
                ->where('billable_type', $this->getMorphClass())
                ->where('billable_id', $this->getKey());
        })->first();
    }

    public function defaultPaymentMethod(): ?PaymentMethod
    {
        return $this->paymentMethods()->where('is_default', true)->first();
    }

    public function hasDefaultPaymentMethod(): bool
    {
        return $this->paymentMethods()->where('is_default', true)->exists();
    }

    public function updateDefaultPaymentMethod(PaymentMethod|int|string $paymentMethod): PaymentMethod
    {
        $method = $this->findPaymentMethod($paymentMethod);

        DB::transaction(function () use ($method) {
            $this->paymentMethods()->where('id', '!=', $method->id)->update(['is_default' => false]);
            $method->forceFill(['is_default' => true])->save();
        });

        $this->forceFill(['pm_type' => $method->brand, 'pm_last_four' => $method->last_four])->save();

        return $method;
    }

    /**
     * Delete a card at the gateway and locally. Subscriptions using it fall back to the default card.
     */
    public function deletePaymentMethod(PaymentMethod|int|string $paymentMethod): void
    {
        $method = $this->findPaymentMethod($paymentMethod);

        if (! $method) {
            return;
        }

        $method->deleteFromGateway();
        $this->subscriptions()->where('payment_method_id', $method->id)->update(['payment_method_id' => null]);

        if ($method->is_default) {
            $next = $this->paymentMethods()->first();

            $next
                ? $this->updateDefaultPaymentMethod($next)
                : $this->forceFill(['pm_type' => null, 'pm_last_four' => null])->save();
        }
    }

    public function deletePaymentMethods(): void
    {
        $this->paymentMethods()->get()->each(fn (PaymentMethod $method) => $this->deletePaymentMethod($method));
    }

    /**
     * Collect and save a card on a 3DS / hosted page by charging a small amount and refunding it.
     *
     * Options: success_url, cancel_url, card (CardData), amount (minor units, default the gateway minimum).
     */
    public function setupPaymentMethod(array|PaymentOptions $options = []): Checkout
    {
        $options = PaymentOptions::from($options)->toArray();
        $gateway = $options['gateway'] ?? config('cashier.gateway');
        $amount = (int) ($options['amount'] ?? Cashier::gateway($gateway)->capabilities()->minimumCharge);

        return $this->pay($amount, [
            'save_card' => true,
            'description' => __('Card verification'),
            'metadata' => ['cashier_setup' => true] + ($options['metadata'] ?? []),
        ] + $options);
    }
}
