<?php

namespace CashierCore\Tests\Feature;

use CashierCore\Billing\RefundSettler;
use CashierCore\Events\PaymentRefunded;
use CashierCore\Events\RefundFailed;
use CashierCore\Events\RefundReconciliationStalled;
use CashierCore\Models\Payment;
use CashierCore\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;

/**
 * Refunds that the gateway settles later (RefundResult::pending()).
 */
class RefundsTest extends TestCase
{
    public function test_a_pending_refund_counts_against_the_refundable_amount_until_the_webhook_settles_it(): void
    {
        Event::fake([PaymentRefunded::class]);
        $payment = $this->paidPayment(10000);
        $this->gateway->refundsSettleLater();

        $refund = $payment->refund(2500);

        $this->assertTrue($refund->isPending());
        $this->assertNotNull($refund->gateway_refund_id);
        $this->assertSame(0, $payment->fresh()->refunded_amount);
        $this->assertSame(7500, $payment->fresh()->refundableAmount());
        Event::assertNotDispatched(PaymentRefunded::class);

        try {
            $payment->fresh()->refund(8000);
            $this->fail('A pending refund must not be refundable twice.');
        } catch (InvalidArgumentException) {
        }

        $this->refundWebhook('refunded', $payment, 2500);
        $this->refundWebhook('refunded', $payment, 2500); // redelivered

        $this->assertTrue($refund->fresh()->isSucceeded());
        $this->assertSame(2500, $payment->fresh()->refunded_amount);
        $this->assertSame(7500, $payment->fresh()->refundableAmount());
        Event::assertDispatchedTimes(PaymentRefunded::class, 1);
    }

    public function test_the_webhook_matches_the_pending_refund_by_amount(): void
    {
        $payment = $this->paidPayment(10000);
        $this->gateway->refundsSettleLater();

        $first = $payment->refund(1000);
        $second = $payment->fresh()->refund(3000);

        $this->refundWebhook('refunded', $payment, 3000);

        $this->assertTrue($first->fresh()->isPending());
        $this->assertTrue($second->fresh()->isSucceeded());
        $this->assertSame(3000, $payment->fresh()->refunded_amount);
        $this->assertSame(6000, $payment->fresh()->refundableAmount());
    }

    public function test_a_failed_refund_webhook_frees_the_amount(): void
    {
        Event::fake([PaymentRefunded::class, RefundFailed::class]);
        $payment = $this->paidPayment(10000);
        $this->gateway->refundsSettleLater();

        $refund = $payment->refund();
        $this->assertSame(0, $payment->fresh()->refundableAmount());

        $this->refundWebhook('refund_failed', $payment, 10000);

        $this->assertTrue($refund->fresh()->isFailed());
        $this->assertSame(0, $payment->fresh()->refunded_amount);
        $this->assertSame(10000, $payment->fresh()->refundableAmount());
        Event::assertDispatched(RefundFailed::class);
        Event::assertNotDispatched(PaymentRefunded::class);
    }

    public function test_the_billing_run_settles_pending_refunds_through_the_gateway_lookup(): void
    {
        Event::fake([PaymentRefunded::class, RefundFailed::class]);
        $payment = $this->paidPayment(10000);
        $this->gateway->refundsSettleLater();

        $settled = $payment->refund(4000);
        $rejected = $payment->fresh()->refund(1000);
        $waiting = $payment->fresh()->refund(500);

        $this->gateway->settleRefund($settled->idempotency_key);
        $this->gateway->settleRefund($rejected->idempotency_key, succeeded: false);

        // Not looked up before reconcile_after_minutes.
        $this->assertSame(0, app(RefundSettler::class)->reconcile());

        $this->travel(3)->minutes();
        $this->artisan('cashier:bill')->run();

        $this->assertTrue($settled->fresh()->isSucceeded());
        $this->assertTrue($rejected->fresh()->isFailed());
        $this->assertSame('Rejected by the bank', $rejected->fresh()->failure_message);
        $this->assertTrue($waiting->fresh()->isPending());
        $this->assertSame(4000, $payment->fresh()->refunded_amount);
        $this->assertSame(5500, $payment->fresh()->refundableAmount());
        Event::assertDispatchedTimes(PaymentRefunded::class, 1);
        Event::assertDispatchedTimes(RefundFailed::class, 1);
    }

    public function test_a_refund_the_gateway_never_saw_fails_and_a_stuck_one_is_reported(): void
    {
        Event::fake([RefundReconciliationStalled::class]);
        $payment = $this->paidPayment(10000);
        $this->gateway->refundsSettleLater();

        $lost = $payment->refund(1000);
        unset($this->gateway->refundLedger[$lost->idempotency_key]);
        $stuck = $payment->fresh()->refund(2000);

        $this->travel(16)->minutes();
        app(RefundSettler::class)->reconcile();

        $this->assertTrue($lost->fresh()->isFailed());
        $this->assertTrue($stuck->fresh()->isPending());
        Event::assertNotDispatched(RefundReconciliationStalled::class);

        $this->travel(1)->days();
        app(RefundSettler::class)->reconcile();

        Event::assertDispatched(RefundReconciliationStalled::class, fn ($event) => $event->refund->is($stuck));
    }

    public function test_a_refund_made_outside_cashier_is_recorded_once_when_it_has_an_id(): void
    {
        Event::fake([PaymentRefunded::class]);
        $payment = $this->paidPayment(10000);

        // Without a refund id a redelivery could not be told apart: ignored.
        $this->refundWebhook('refunded', $payment, 1500);
        $this->assertSame(0, $payment->fresh()->refunded_amount);

        $this->refundWebhook('refunded', $payment, 1500, 'panel_1');
        $this->refundWebhook('refunded', $payment, 1500, 'panel_1');

        $this->assertSame(1500, $payment->fresh()->refunded_amount);
        $this->assertSame('external', $payment->refunds()->sole()->reason);
        Event::assertDispatchedTimes(PaymentRefunded::class, 1);

        // Never more than what is left.
        $this->refundWebhook('refunded', $payment, 9000, 'panel_2');
        $this->assertSame(1500, $payment->fresh()->refunded_amount);
    }

    public function test_synchronous_refunds_are_unchanged(): void
    {
        Event::fake([PaymentRefunded::class]);
        $payment = $this->paidPayment(10000);

        $refund = $payment->refund(2500);

        $this->assertTrue($refund->isSucceeded());
        $this->assertSame(2500, $payment->fresh()->refunded_amount);
        Event::assertDispatchedTimes(PaymentRefunded::class, 1);
    }

    protected function paidPayment(int $amount): Payment
    {
        return $this->customerWithCard()->charge($amount);
    }

    protected function refundWebhook(string $type, Payment $payment, int $amount, ?string $refundId = null): void
    {
        $this->postJson(route('cashier.webhook', 'fake'), array_filter([
            'type' => $type,
            'idempotency_key' => $payment->idempotency_key,
            'amount' => $amount,
            'currency' => $payment->currency,
            'gateway_refund_id' => $refundId,
        ]), ['X-Fake-Signature' => 'valid'])->assertOk();
    }
}
