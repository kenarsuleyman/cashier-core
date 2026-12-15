<?php

namespace CashierCore\Billing;

use CashierCore\Cashier;
use CashierCore\Checkout;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Exceptions\InvalidCustomer;
use CashierCore\Exceptions\InvalidGatewayRequest;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\LineItem;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Models\Invoice;
use CashierCore\Models\Payment;
use CashierCore\Models\PaymentMethod;
use CashierCore\Models\Refund;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Every movement of money goes through here.
 *
 * Write-ahead: a payment row is committed before the gateway is called, so a
 * charge whose outcome is unknown is reconciled (looked up), never re-sent.
 */
class PaymentProcessor
{
    public function __construct(protected PaymentFinalizer $finalizer, protected RefundSettler $refunds)
    {
    }

    /**
     * Charge an open invoice with a stored card (without 3DS).
     *
     * @param  bool  $throw  false for the billing run; true when the caller wants an exception on failure.
     *
     * @throws IncompletePayment when $throw is true and the payment did not succeed.
     */
    public function collectInvoice(Invoice $invoice, bool $throw = false, ?PaymentMethod $paymentMethod = null): Payment
    {
        $billable = $invoice->billable;
        $paymentMethod ??= $invoice->subscription?->paymentMethod ?? $billable->defaultPaymentMethod();
        $gateway = $paymentMethod?->gateway ?? $invoice->subscription?->gateway ?? config('cashier.gateway');

        $payment = DB::transaction(function () use ($invoice, $paymentMethod, $gateway) {
            $invoice = Invoice::query()->lockForUpdate()->find($invoice->id);

            if (! $invoice->isOpen() || $invoice->amount_due <= 0) {
                throw new InvalidArgumentException("Invoice [{$invoice->id}] is not open for payment.");
            }

            $inFlight = $invoice->payments()->whereIn('status', [PaymentStatus::Processing, PaymentStatus::Pending])->first();

            if ($inFlight) {
                return $inFlight;
            }

            return $this->newPayment($invoice->billable, $gateway, new Money($invoice->amount_due, $invoice->currency), [
                'invoice_id' => $invoice->id,
                'subscription_id' => $invoice->subscription_id,
                'payment_method_id' => $paymentMethod?->id,
                'attempt' => $invoice->attempt_count + 1,
                'off_session' => true,
                'status' => PaymentStatus::Processing,
                'description' => $this->invoiceDescription($invoice),
            ]);
        });

        if ($payment->wasRecentlyCreated) {
            $result = $paymentMethod
                ? $this->sendCharge($payment, $paymentMethod, LineItemAllocator::allocate($invoice->fresh('lines')))
                : ChargeResult::failed($payment->idempotency_key, 'no_payment_method', 'The customer has no payment method.', DeclineType::Hard);

            $payment = $this->finalizer->finalize($payment, $result);
        }

        if ($throw) {
            $this->throwUnlessSucceeded($payment);
        }

        return $payment;
    }

    /**
     * Charge a stored card for an amount that is not tied to an invoice.
     *
     * @throws IncompletePayment
     */
    public function chargeOffSession(Model $billable, Money $amount, PaymentMethod $paymentMethod, array $options = []): Payment
    {
        $payment = $this->newPayment($billable, $paymentMethod->gateway, $amount, [
            'payment_method_id' => $paymentMethod->id,
            'off_session' => true,
            'status' => PaymentStatus::Processing,
            'description' => $options['description'] ?? __('Payment'),
            'metadata' => $options['metadata'] ?? null,
            'gateway_state' => $this->initialState($options),
        ]);

        $items = $options['items'] ?? [new LineItem('charge', $payment->description, $amount, category: $options['category'] ?? 'General')];

        $payment = $this->finalizer->finalize($payment, $this->sendCharge(
            $payment, $paymentMethod, $items, recurring: false, installments: (int) ($options['installments'] ?? 1),
        ));

        $this->throwUnlessSucceeded($payment);

        return $payment;
    }

    /**
     * Start a payment the customer completes on a 3DS or hosted page.
     *
     * @param  Model|CustomerProfile  $billable  a CustomerProfile for a guest
     * @param  CardData|PaymentMethod|null  $source  null = the gateway's hosted page.
     */
    public function beginOnSession(
        Model|CustomerProfile $billable,
        Money $amount,
        CardData|PaymentMethod|null $source,
        array $options = [],
        ?Invoice $invoice = null,
    ): Checkout {
        $gateway = $source instanceof PaymentMethod ? $source->gateway : ($invoice?->subscription?->gateway ?? $options['gateway'] ?? config('cashier.gateway'));

        $payment = $this->newPayment($billable, $gateway, $amount, [
            'invoice_id' => $invoice?->id,
            'subscription_id' => $invoice?->subscription_id,
            'payment_method_id' => $source instanceof PaymentMethod ? $source->id : null,
            'attempt' => $invoice ? $invoice->attempt_count + 1 : 1,
            'off_session' => false,
            'save_card' => (bool) ($options['save_card'] ?? ($invoice?->subscription_id !== null)),
            'status' => PaymentStatus::RequiresAction,
            'description' => $options['description'] ?? ($invoice ? $this->invoiceDescription($invoice) : __('Payment')),
            'success_url' => $options['success_url'] ?? null,
            'cancel_url' => $options['cancel_url'] ?? null,
            'metadata' => $options['metadata'] ?? null,
            'gateway_state' => $this->initialState($options),
        ]);

        $items = $invoice
            ? LineItemAllocator::allocate($invoice->fresh('lines'))
            : ($options['items'] ?? [new LineItem('charge', $payment->description, $amount, category: $options['category'] ?? 'General')]);

        $action = Cashier::gateway($gateway)->beginOnSession(new OnSessionChargeRequest(
            amount: $amount,
            customer: $payment->customerProfile(),
            idempotencyKey: $payment->idempotency_key,
            items: $items,
            source: $source instanceof PaymentMethod ? $source->toCardToken() : $source,
            saveCard: $payment->save_card,
            returnUrl: route('cashier.callback', [$gateway, $payment->id]),
            description: $payment->description,
            recurring: $invoice?->subscription_id !== null,
            installments: (int) ($options['installments'] ?? 1),
            metadata: $options['metadata'] ?? [],
        ));

        $payment->forceFill(['gateway_reference' => $action->gatewayReference, 'gateway_state' => ($action->state + ($payment->gateway_state ?? [])) ?: null])->save();

        return new Checkout($payment, $action);
    }

    /**
     * Start a new on-session attempt for an unpaid one-off payment (its pay link).
     * Check blockingAttempt() first.
     */
    public function retryOnSession(Payment $payment): Checkout
    {
        $checkout = $this->beginOnSession($payment->isGuest() ? $payment->customerProfile() : $payment->billable, $payment->money(), $payment->paymentMethod, [
            'gateway' => $payment->gateway,
            'success_url' => $payment->success_url,
            'cancel_url' => $payment->cancel_url,
            'description' => $payment->description,
            'save_card' => $payment->save_card,
            'installments' => $payment->installments(),
            'metadata' => $payment->metadata,
        ]);

        // Linked before the customer sees the page, so that no attempt can be paid unnoticed.
        DB::transaction(function () use ($payment, $checkout) {
            $original = Payment::query()->lockForUpdate()->find($payment->originalAttempt()->id);
            $attempt = $checkout->payment;

            $attempt->forceFill(['gateway_state' => ($attempt->gateway_state ?? []) + [Payment::STATE_RETRY_OF => $original->id]])->save();
            $original->forceFill(['gateway_state' => array_merge($original->gateway_state ?? [], [
                Payment::STATE_RETRIES => [...($original->gateway_state[Payment::STATE_RETRIES] ?? []), $attempt->id],
            ])])->save();
        });

        return $checkout;
    }

    /**
     * The attempt that forbids starting another one: it was paid, or its outcome is not known yet.
     *
     * An attempt still waiting for the customer is looked up at the gateway first, because it may
     * have been paid without its callback reaching us. If it was not paid, the customer may try again.
     *
     * @param  iterable<Payment>  $attempts
     */
    public function blockingAttempt(iterable $attempts): ?Payment
    {
        $attempts = collect($attempts);

        $blocking = $attempts->first(fn (Payment $payment) => $payment->isSucceeded())
            ?? $attempts->first(fn (Payment $payment) => in_array($payment->status, [PaymentStatus::Processing, PaymentStatus::Pending], true));

        if ($blocking) {
            return $blocking;
        }

        foreach ($attempts->where('status', PaymentStatus::RequiresAction) as $payment) {
            try {
                if ($this->settleIfPaid($payment)) {
                    return $payment->refresh();
                }
            } catch (Throwable $e) {
                report($e);

                return $payment;
            }
        }

        return null;
    }

    /**
     * Look up a payment that waits for the customer, and finalize it if it was paid.
     *
     * Any other answer is ignored: the customer may still be on the bank's page, which
     * some gateways report as failed (iyzico: INIT_THREEDS).
     */
    public function settleIfPaid(Payment $payment): bool
    {
        $result = Cashier::gateway($payment->gateway)->findPayment(
            PaymentLookup::byIdempotencyKey($payment->idempotency_key, $payment->money()),
        );

        if (! $result?->successful()) {
            return false;
        }

        $this->refundVerification($this->finalizer->finalize($payment, $result));

        return true;
    }

    /**
     * Complete an on-session payment from the gateway callback.
     */
    public function completeOnSession(Payment $payment, Request $request): Payment
    {
        if ($payment->status->isFinal()) {
            return $payment;
        }

        try {
            $result = Cashier::gateway($payment->gateway)->completeOnSession($request, new PendingPaymentContext(
                paymentId: $payment->id,
                idempotencyKey: $payment->idempotency_key,
                amount: $payment->money(),
                gatewayReference: $payment->gateway_reference,
                customer: $payment->customerProfile(),
                saveCard: $payment->save_card,
                metadata: $payment->metadata ?? [],
                state: Arr::except($payment->gateway_state ?? [], Payment::ENGINE_STATE),
            ));
        } catch (InvalidSignature $e) {
            $result = ChargeResult::failed($payment->idempotency_key, 'invalid_signature', $e->getMessage(), DeclineType::Hard);
        }

        $payment = $this->finalizer->finalize($payment, $result);

        $this->refundVerification($payment);

        return $payment->refresh();
    }

    /**
     * Card verification charges (setupPaymentMethod) are refunded right away.
     */
    protected function refundVerification(Payment $payment): void
    {
        if ($payment->isSucceeded() && ($payment->metadata['cashier_setup'] ?? false) && $payment->refundableAmount() === $payment->amount) {
            rescue(fn () => $this->refund($payment, reason: 'card_verification'));
        }
    }

    /**
     * Refund a payment, fully or partially.
     */
    public function refund(Payment $payment, ?int $amount = null, ?string $reason = null): Refund
    {
        // Pending refunds count against what is left, so a payment is never refunded twice.
        $refund = DB::transaction(function () use ($payment, $amount, $reason) {
            $payment = Payment::query()->lockForUpdate()->find($payment->id);
            $amount ??= $payment->refundableAmount();

            if (! $payment->isSucceeded() || $amount <= 0 || $amount > $payment->refundableAmount()) {
                throw new InvalidArgumentException("Payment [{$payment->id}] cannot be refunded by {$amount}.");
            }

            return $payment->refunds()->create([
                'amount' => $amount,
                'currency' => $payment->currency,
                'idempotency_key' => Cashier::newIdempotencyKey('rf'),
                'status' => 'pending',
                'reason' => $reason,
            ]);
        });

        try {
            $result = Cashier::gateway($payment->gateway)->refund(new RefundRequest(
                gatewayPaymentId: (string) $payment->gateway_payment_id,
                paymentIdempotencyKey: $payment->idempotency_key,
                amount: new Money($refund->amount, $refund->currency),
                idempotencyKey: $refund->idempotency_key,
                reason: $reason,
            ));
        } catch (InvalidGatewayRequest $e) {
            // Rejected before anything was refunded. Other errors leave the refund
            // pending: its outcome is unknown until the reconciler looks it up.
            $refund->forceFill(['status' => 'failed', 'failure_message' => $e->getMessage()])->save();

            throw $e;
        }

        $refund = $this->refunds->settle($refund, $result);
        $payment->refresh();

        return $refund;
    }

    protected function sendCharge(Payment $payment, PaymentMethod $paymentMethod, array $items, bool $recurring = true, int $installments = 1): ChargeResult
    {
        try {
            return Cashier::gateway($payment->gateway)->charge(new ChargeRequest(
                amount: $payment->money(),
                card: $paymentMethod->toCardToken(),
                customer: $payment->customerProfile(),
                idempotencyKey: $payment->idempotency_key,
                items: $items,
                description: (string) $payment->description,
                orderReference: $payment->invoice?->number,
                recurring: $recurring,
                installments: $installments,
                metadata: $payment->metadata ?? [],
            ));
        } catch (InvalidGatewayRequest $e) {
            // The gateway rejected the request itself: nothing was charged.
            return ChargeResult::failed($payment->idempotency_key, $e->errorCode ?? 'invalid_request', $e->getMessage(), DeclineType::Hard);
        } catch (Throwable $e) {
            report($e);

            // We cannot know whether the gateway charged the card: reconcile before retrying.
            return ChargeResult::unknown($payment->idempotency_key, $e->getMessage());
        }
    }

    protected function newPayment(Model|CustomerProfile $billable, string $gateway, Money $amount, array $attributes): Payment
    {
        $guest = $billable instanceof CustomerProfile;

        if (! $guest && ! method_exists($billable, 'cashierCustomerProfile')) {
            throw InvalidCustomer::missingDetails($billable, 'Billable trait');
        }

        return Payment::create(array_merge([
            'billable_type' => $guest ? null : $billable->getMorphClass(),
            'billable_id' => $guest ? null : $billable->getKey(),
            'gateway' => $gateway,
            'idempotency_key' => Cashier::newIdempotencyKey(),
            'amount' => $amount->amount,
            'currency' => $amount->currency,
            'customer_snapshot' => ($guest ? $billable : $billable->cashierCustomerProfile($gateway))->toArray(),
        ], $attributes));
    }

    /**
     * Installments are kept with the payment, so that the pay page can start a new attempt with the same plan.
     */
    protected function initialState(array $options): ?array
    {
        $installments = (int) ($options['installments'] ?? 1);

        return $installments > 1 ? [Payment::STATE_INSTALLMENTS => $installments] : null;
    }

    protected function invoiceDescription(Invoice $invoice): string
    {
        return $invoice->number ? __('Invoice :number', ['number' => $invoice->number]) : __('Invoice');
    }

    protected function throwUnlessSucceeded(Payment $payment): void
    {
        if ($payment->isSucceeded()) {
            return;
        }

        throw match (true) {
            $payment->isProcessing() => IncompletePayment::unknown($payment),
            $payment->decline_type === DeclineType::Authentication => IncompletePayment::actionRequired($payment),
            default => IncompletePayment::failed($payment),
        };
    }
}
