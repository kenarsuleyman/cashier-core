<?php

namespace CashierCore\Models;

use CashierCore\Billing\PaymentProcessor;
use CashierCore\Cashier;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\Money;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One attempt to collect money through a gateway (the write-ahead ledger).
 *
 * @property string $id
 * @property string $gateway
 * @property string|null $gateway_payment_id
 * @property string $idempotency_key
 * @property int $amount
 * @property int $refunded_amount
 * @property string $currency
 * @property PaymentStatus $status
 * @property int $attempt
 * @property bool $off_session
 * @property bool $save_card
 * @property DeclineType|null $decline_type
 * @property string|null $failure_code
 * @property string|null $failure_message
 * @property string|null $gateway_reference
 * @property array|null $gateway_state driver-private state of an on-session payment, plus the engine's own keys (ENGINE_STATE)
 * @property \Illuminate\Support\Carbon|null $paid_at
 */
class Payment extends Model
{
    use HasUlids;

    protected $table = 'cashier_payments';

    protected $guarded = [];

    /** Keys in gateway_state that belong to the engine: drivers don't see them. */
    public const STATE_INSTALLMENTS = '_installments';

    public const STATE_RETRY_OF = '_retry_of';

    public const STATE_RETRIES = '_retries';

    public const ENGINE_STATE = [self::STATE_INSTALLMENTS, self::STATE_RETRY_OF, self::STATE_RETRIES];

    protected $casts = [
        'status' => PaymentStatus::class,
        'decline_type' => DeclineType::class,
        'off_session' => 'boolean',
        'save_card' => 'boolean',
        'customer_snapshot' => 'array',
        'metadata' => 'array',
        'raw' => 'array',
        'gateway_state' => 'array',
        'paid_at' => 'datetime',
    ];

    public function billable()
    {
        return $this->morphTo();
    }

    public function owner()
    {
        return $this->billable();
    }

    public function subscription()
    {
        return $this->belongsTo(Cashier::$subscriptionModel);
    }

    public function invoice()
    {
        return $this->belongsTo(Invoice::class);
    }

    public function paymentMethod()
    {
        return $this->belongsTo(PaymentMethod::class)->withTrashed();
    }

    public function refunds()
    {
        return $this->hasMany(Refund::class);
    }

    public function money(): Money
    {
        return new Money($this->amount, $this->currency);
    }

    public function amount(): string
    {
        return Cashier::formatAmount($this->amount, $this->currency);
    }

    public function rawAmount(): int
    {
        return $this->amount;
    }

    /**
     * Paid without an account (Checkout::guest()). The details are in customerProfile().
     */
    public function isGuest(): bool
    {
        return $this->billable_type === null;
    }

    public function isSucceeded(): bool
    {
        return $this->status === PaymentStatus::Succeeded;
    }

    public function isFailed(): bool
    {
        return $this->status === PaymentStatus::Failed;
    }

    public function isProcessing(): bool
    {
        return $this->status === PaymentStatus::Processing;
    }

    public function requiresAction(): bool
    {
        return $this->status === PaymentStatus::RequiresAction;
    }

    public function isRefundable(): bool
    {
        return $this->isSucceeded() && $this->refundableAmount() > 0;
    }

    /**
     * What can still be refunded (minor units): refunds the gateway has not settled yet are already counted.
     */
    public function refundableAmount(): int
    {
        return max(0, $this->amount - $this->refunded_amount - $this->pendingRefundAmount());
    }

    public function pendingRefundAmount(): int
    {
        return (int) $this->refunds()->where('status', 'pending')->sum('amount');
    }

    /**
     * The number of installments asked for (1 = a single payment).
     */
    public function installments(): int
    {
        return max(1, (int) ($this->gateway_state[self::STATE_INSTALLMENTS] ?? 1));
    }

    /**
     * All attempts to pay the same thing: the original payment and those started from its pay link.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, static>
     */
    public function attempts()
    {
        $original = $this->originalAttempt();

        return static::query()
            ->whereKey([$original->id, $this->id, ...($original->gateway_state[self::STATE_RETRIES] ?? [])])
            ->orderBy('id')
            ->get();
    }

    public function originalAttempt(): static
    {
        $id = $this->gateway_state[self::STATE_RETRY_OF] ?? null;

        return ($id ? static::query()->find($id) : null) ?? $this;
    }

    /**
     * A signed link (valid 7 days) where the customer completes this payment (3DS / hosted page).
     */
    public function payUrl(): string
    {
        return \Illuminate\Support\Facades\URL::temporarySignedRoute('cashier.payments.show', now()->addDays(7), ['payment' => $this->id]);
    }

    public function customerProfile(): ?CustomerProfile
    {
        return $this->customer_snapshot ? CustomerProfile::fromArray($this->customer_snapshot) : null;
    }

    /**
     * Refund the payment, fully or partially (amount in minor units).
     */
    public function refund(?int $amount = null, ?string $reason = null): Refund
    {
        return app(PaymentProcessor::class)->refund($this, $amount, $reason);
    }
}
