<?php

namespace CashierCore;

use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Models\Payment;
use Illuminate\Contracts\Support\Responsable;

/**
 * An on-session payment waiting for the customer (3DS page or hosted checkout).
 * Return it from a controller to send the customer there.
 */
class Checkout implements Responsable
{
    public function __construct(public readonly Payment $payment, public readonly PendingAction $action)
    {
    }

    /**
     * Start a payment for someone without an account, e.g. ['name' => ..., 'email' => ..., 'phone' => ...].
     *
     * @param  array<string, mixed>  $details  see GuestCheckout::DETAILS
     */
    public static function guest(array $details): GuestCheckout
    {
        return new GuestCheckout($details);
    }

    public function payment(): Payment
    {
        return $this->payment;
    }

    /**
     * The hosted page URL, for gateways that redirect.
     */
    public function url(): ?string
    {
        return $this->action->kind === PendingAction::REDIRECT ? $this->action->content : null;
    }

    public function toResponse($request)
    {
        return $this->action->toResponse($request);
    }
}
