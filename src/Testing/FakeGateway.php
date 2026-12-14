<?php

namespace CashierCore\Testing;

use CashierCore\Contracts\ChecksHealth;
use CashierCore\Contracts\Gateway;
use CashierCore\Contracts\ReconcilesRefunds;
use CashierCore\Contracts\UpdatesCards;
use CashierCore\Enums\ChargeStatus;
use CashierCore\Enums\DeclineType;
use CashierCore\Enums\WebhookType;
use CashierCore\Exceptions\InvalidSignature;
use CashierCore\Gateway\Data\Capabilities;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Gateway\Data\CardToken;
use CashierCore\Gateway\Data\ChargeRequest;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\CustomerProfile;
use CashierCore\Gateway\Data\HealthCheck;
use CashierCore\Gateway\Data\Money;
use CashierCore\Gateway\Data\OnSessionChargeRequest;
use CashierCore\Gateway\Data\PaymentLookup;
use CashierCore\Gateway\Data\PendingAction;
use CashierCore\Gateway\Data\PendingPaymentContext;
use CashierCore\Gateway\Data\RefundLookup;
use CashierCore\Gateway\Data\RefundRequest;
use CashierCore\Gateway\Data\RefundResult;
use CashierCore\Gateway\Data\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

/**
 * In-memory gateway for tests: Cashier::fake().
 *
 *   $fake->declineNext('insufficient_funds');
 *   $fake->timeoutNext(actuallyCharged: true);
 *   $fake->assertCharged(19900);
 *   $fake->refundsSettleLater(); ... $fake->settleRefund($refund->idempotency_key);
 */
class FakeGateway implements ChecksHealth, Gateway, ReconcilesRefunds, UpdatesCards
{
    /** @var array<string, CardToken> */
    public array $cards = [];

    /** @var list<ChargeRequest> every charge attempt received */
    public array $chargeRequests = [];

    /** @var array<string, ChargeResult> what the "gateway" recorded, by idempotency key */
    public array $ledger = [];

    /** @var list<RefundRequest> */
    public array $refunds = [];

    /** @var array<string, RefundResult> the "gateway's" refund states, by refund idempotency key */
    public array $refundLedger = [];

    protected bool $refundsSettleLater = false;

    /** @var list<OnSessionChargeRequest> */
    public array $onSessionRequests = [];

    /** @var list<PendingPaymentContext> contexts handed back to completeOnSession() */
    public array $completedContexts = [];

    /** @var list<callable(string): ChargeResult> scripted outcomes for the next charges */
    protected array $script = [];

    public function __construct(protected ?Capabilities $capabilities = null)
    {
    }

    public function name(): string
    {
        return 'fake';
    }

    public function capabilities(): Capabilities
    {
        return $this->capabilities ?? new Capabilities(hostedCheckout: true, hostedCheckoutReturnsToken: true, minimumCharge: 100);
    }

    // ------------------------------------------------------------- scripting

    public function succeedNext(): static
    {
        $this->script[] = fn (ChargeRequest $request) => $this->success($request->idempotencyKey, $request->amount);

        return $this;
    }

    public function declineNext(string $code = 'insufficient_funds', DeclineType $type = DeclineType::Soft, string $message = 'Declined'): static
    {
        $this->script[] = fn (ChargeRequest $request) => $this->record(ChargeResult::failed($request->idempotencyKey, $code, $message, $type, 'fake_'.Str::random(8)));

        return $this;
    }

    public function requireActionNext(): static
    {
        $this->script[] = fn (ChargeRequest $request) => ChargeResult::requiresAction($request->idempotencyKey, 'authentication_required', '3DS required');

        return $this;
    }

    /**
     * The next charge times out. When $actuallyCharged the "gateway" did charge (found by findPayment).
     */
    public function timeoutNext(bool $actuallyCharged = true): static
    {
        $this->script[] = function (ChargeRequest $request) use ($actuallyCharged) {
            if ($actuallyCharged) {
                $this->success($request->idempotencyKey, $request->amount);
            }

            return ChargeResult::unknown($request->idempotencyKey, 'Gateway timeout');
        };

        return $this;
    }

    /**
     * Refunds answer pending from now on, as with gateways that settle refunds later.
     * Settle them at the "gateway" with settleRefund(); the reconciler then finds them.
     */
    public function refundsSettleLater(bool $later = true): static
    {
        $this->refundsSettleLater = $later;

        return $this;
    }

    public function settleRefund(string $idempotencyKey, bool $succeeded = true): static
    {
        $pending = $this->refundLedger[$idempotencyKey];

        $this->refundLedger[$idempotencyKey] = $succeeded
            ? RefundResult::succeeded($pending->amount, $pending->gatewayRefundId)
            : RefundResult::failed($pending->amount, 'refund_rejected', 'Rejected by the bank', $pending->gatewayRefundId);

        return $this;
    }

    // -------------------------------------------------------------- contract

    public function saveCard(CustomerProfile $customer, CardData $card): CardToken
    {
        $token = new CardToken(
            gateway: 'fake',
            customerReference: $customer->gatewayReference ?? 'cus_'.Str::random(10),
            token: 'card_'.Str::random(12),
            brand: str_starts_with($card->digits(), '4') ? 'VISA' : 'MASTER_CARD',
            type: 'credit',
            lastFour: $card->lastFour(),
            expiryMonth: (int) $card->expiryMonth,
            expiryYear: (int) $card->expiryYear,
            bin: $card->bin(),
            alias: $card->alias,
        );

        return $this->cards[$token->token] = $token;
    }

    public function listCards(CustomerProfile $customer): array
    {
        return array_values(array_filter($this->cards, fn (CardToken $card) => $card->customerReference === $customer->gatewayReference));
    }

    public function deleteCard(CardToken $card): void
    {
        unset($this->cards[$card->token]);
    }

    public function updateCard(CardToken $card, ?int $expiryMonth = null, ?int $expiryYear = null, ?string $holderName = null): CardToken
    {
        unset($this->cards[$card->token]);

        $updated = new CardToken('fake', $card->customerReference, 'card_'.Str::random(12), $card->brand, $card->type, $card->lastFour,
            $expiryMonth ?? $card->expiryMonth, $expiryYear ?? $card->expiryYear, $card->bin);

        return $this->cards[$updated->token] = $updated;
    }

    public function charge(ChargeRequest $request): ChargeResult
    {
        $this->chargeRequests[] = $request;

        Assert::assertSame($request->amount->amount, array_sum(array_map(fn ($item) => $item->amount->amount, $request->items)), 'Basket items must add up to the charged amount.');

        foreach ($request->items as $item) {
            Assert::assertGreaterThan(0, $item->amount->amount, 'Basket items must be positive.');
        }

        if (isset($this->ledger[$request->idempotencyKey])) {
            Assert::fail("Idempotency key [{$request->idempotencyKey}] was sent twice: this would double charge on iyzico.");
        }

        $next = array_shift($this->script);

        return $next ? $next($request) : $this->success($request->idempotencyKey, $request->amount);
    }

    public function beginOnSession(OnSessionChargeRequest $request): PendingAction
    {
        $this->onSessionRequests[] = $request;

        return PendingAction::redirect('https://fake-gateway.test/pay/'.$request->idempotencyKey, $request->idempotencyKey,
            state: ['flow' => $request->source === null ? 'hosted' : 'card', 'save' => $request->saveCard]);
    }

    /**
     * Simulate the gateway callback with ?status=success|fail on the callback request.
     */
    public function completeOnSession(Request $callback, PendingPaymentContext $context): ChargeResult
    {
        $this->completedContexts[] = $context;

        if ($callback->input('signature') === 'invalid') {
            throw InvalidSignature::callback('fake');
        }

        if ($callback->input('status', 'success') !== 'success') {
            return $this->record(ChargeResult::failed($context->idempotencyKey, 'declined', 'Declined on the payment page', DeclineType::Soft));
        }

        $card = null;

        // ?card=later: the gateway reports the stored card only in its webhook (as PayTR does).
        if ($context->saveCard && $callback->input('card') !== 'later') {
            $card = $this->saveCard($context->customer, new CardData('5528790000000008', 'Test Holder', '12', '2030'));
        }

        return $this->record(ChargeResult::succeeded($context->idempotencyKey, 'fake_'.Str::random(8), $context->amount, $card));
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $this->refunds[] = $request;

        $id = 'rf_'.Str::random(8);

        return $this->refundLedger[$request->idempotencyKey] = $this->refundsSettleLater
            ? RefundResult::pending($request->amount, $id)
            : RefundResult::succeeded($request->amount, $id);
    }

    public function findRefund(RefundLookup $lookup): ?RefundResult
    {
        return $this->refundLedger[$lookup->idempotencyKey] ?? null;
    }

    public function findPayment(PaymentLookup $lookup): ?ChargeResult
    {
        return $lookup->idempotencyKey ? ($this->ledger[$lookup->idempotencyKey] ?? null) : null;
    }

    /**
     * Webhook body: {"type": "payment_succeeded", "idempotency_key": "...", "amount": 1000, "currency": "TRY"}
     * with header X-Fake-Signature: valid.
     */
    public function parseWebhook(Request $request): WebhookEvent
    {
        if ($request->header('X-Fake-Signature') !== 'valid') {
            throw InvalidSignature::webhook('fake');
        }

        return new WebhookEvent(
            WebhookType::from($request->input('type')),
            $request->input('gateway_payment_id'),
            $request->input('idempotency_key'),
            $request->has('amount') ? new Money((int) $request->input('amount'), $request->input('currency', 'TRY')) : null,
            $request->all(),
            is_array($request->input('saved_card')) ? CardToken::fromArray($request->input('saved_card')) : null,
            $request->input('gateway_refund_id'),
        );
    }

    // ------------------------------------------------------------ assertions

    public function assertCharged(int $amount, int $times = 1): void
    {
        $count = count(array_filter($this->ledger, fn (ChargeResult $result) => $result->successful() && $result->charged?->amount === $amount));

        Assert::assertSame($times, $count, "Expected {$times} successful charge(s) of {$amount}, found {$count}.");
    }

    public function assertNothingCharged(): void
    {
        Assert::assertSame([], array_filter($this->ledger, fn (ChargeResult $result) => $result->successful()), 'Expected no successful charges.');
    }

    public function assertChargeAttempts(int $count): void
    {
        Assert::assertCount($count, $this->chargeRequests);
    }

    public function assertRefunded(int $amount): void
    {
        Assert::assertTrue(
            collect($this->refunds)->contains(fn (RefundRequest $refund) => $refund->amount->amount === $amount),
            "Expected a refund of {$amount}.",
        );
    }

    public function successfulCharges(): array
    {
        return array_values(array_filter($this->ledger, fn (ChargeResult $result) => $result->successful()));
    }

    protected function success(string $key, Money $amount): ChargeResult
    {
        return $this->record(ChargeResult::succeeded($key, 'fake_'.Str::random(8), $amount));
    }

    protected function record(ChargeResult $result): ChargeResult
    {
        if ($result->status !== ChargeStatus::Unknown) {
            $this->ledger[$result->idempotencyKey] = $result;
        }

        return $result;
    }

    public function healthCheck(): array
    {
        return [HealthCheck::pass('fake gateway', 'always healthy')];
    }
}
