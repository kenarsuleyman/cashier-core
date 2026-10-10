<?php

namespace CashierCore\Contracts;

use CashierCore\Gateway\Data\Capabilities;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierCore\Gateway\Data\WebhookEvent;
use Illuminate\Http\Request;

/**
 * A payment gateway driver. The engine owns subscriptions and invoices;
 * a gateway only stores cards, charges them and refunds.
 *
 * Declines and timeouts are reported through ChargeResult, never thrown.
 * Exceptions are reserved for misconfiguration, invalid requests and bad signatures.
 */
interface Gateway
{
    public function name(): string;

    public function capabilities(): Capabilities;

    /**
     * Store a card without charging it. Puts the application in PCI scope.
     */
    public function saveCard(CustomerProfile $customer, CardData $card): CardToken;

    /**
     * @return list<CardToken>
     */
    public function listCards(CustomerProfile $customer): array;

    public function deleteCard(CardToken $card): void;

    /**
     * Charge a stored card without the customer present.
     */
    public function charge(ChargeRequest $request): ChargeResult;

    /**
     * Start a payment that needs the customer (3DS or hosted page).
     */
    public function beginOnSession(OnSessionChargeRequest $request): PendingAction;

    /**
     * Complete an on-session payment from the gateway's callback request.
     */
    public function completeOnSession(Request $callback, PendingPaymentContext $context): ChargeResult;

    public function refund(RefundRequest $request): RefundResult;

    /**
     * Look up a payment to reconcile a charge whose outcome is unknown.
     * Returns null when the gateway has no record of it.
     */
    public function findPayment(PaymentLookup $lookup): ?ChargeResult;

    /**
     * Verify and parse a webhook request.
     *
     * @throws \CashierCore\Exceptions\InvalidSignature
     */
    public function parseWebhook(Request $request): WebhookEvent;
}
