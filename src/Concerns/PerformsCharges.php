<?php

namespace CashierCore\Concerns;

use CashierCore\Billing\PaymentProcessor;
use CashierCore\Checkout;
use CashierCore\Exceptions\InvalidCustomer;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\Money;
use CashierCore\Models\Payment;
use CashierCore\Models\PaymentMethod;
use CashierCore\Models\Refund;
use CashierCore\PaymentOptions;

trait PerformsCharges
{
    public function payments()
    {
        return $this->morphMany(Payment::class, 'billable')->orderByDesc('created_at');
    }

    /**
     * Charge a stored card (without 3DS).
     *
     * @param  int  $amount  minor units
     *
     * @throws \CashierCore\Exceptions\IncompletePayment
     */
    public function charge(int $amount, PaymentMethod|int|string|null $paymentMethod = null, array|PaymentOptions $options = []): Payment
    {
        $options = PaymentOptions::from($options)->toArray();
        $method = $paymentMethod !== null ? $this->findPaymentMethod($paymentMethod) : $this->defaultPaymentMethod();

        if (! $method) {
            throw InvalidCustomer::noPaymentMethod($this);
        }

        return app(PaymentProcessor::class)->chargeOffSession(
            $this,
            new Money($amount, $options['currency'] ?? $this->cashierPreferredCurrency()),
            $method,
            $options,
        );
    }

    /**
     * Let the customer pay on a 3DS / hosted page. Return the Checkout from your controller.
     *
     * See PaymentOptions: success_url, cancel_url, description, card (CardData) or payment_method (stored card
     * for 3DS), save_card, currency, installments, metadata. Without card/payment_method the gateway's hosted page is used.
     */
    public function pay(int $amount, array|PaymentOptions $options = []): Checkout
    {
        $options = PaymentOptions::from($options)->toArray();
        $source = $options['card'] ?? (isset($options['payment_method']) ? $this->findPaymentMethod($options['payment_method']) : null);

        return app(PaymentProcessor::class)->beginOnSession(
            $this,
            new Money($amount, $options['currency'] ?? $this->cashierPreferredCurrency()),
            $source instanceof CardData || $source instanceof PaymentMethod ? $source : null,
            $options,
        );
    }

    /**
     * Hosted checkout for a single product.
     */
    public function checkoutCharge(int $amount, string $name, int $quantity = 1, array|PaymentOptions $options = []): Checkout
    {
        return $this->pay($amount * $quantity, ['description' => $quantity > 1 ? "{$quantity} × {$name}" : $name] + PaymentOptions::from($options)->toArray());
    }

    /**
     * Refund a payment, fully or partially (minor units).
     */
    public function refund(Payment|string $payment, ?int $amount = null, ?string $reason = null): Refund
    {
        $payment = $payment instanceof Payment ? $payment : $this->findPayment($payment);

        return app(PaymentProcessor::class)->refund($payment, $amount, $reason);
    }

    public function findPayment(string $id): ?Payment
    {
        return $this->payments()->whereKey($id)->first();
    }
}
