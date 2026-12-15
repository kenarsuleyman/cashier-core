<?php

namespace CashierCore\Tests\Feature;

use CashierCore\Enums\DeclineType;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Events\PaymentFailed;
use CashierCore\Events\PaymentSucceeded;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Models\Payment;
use CashierCore\Testing\FakeGateway;
use CashierCore\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use RuntimeException;

/**
 * The customer paid on the bank's page, but neither the callback nor a webhook reached us.
 */
class LostCallbackTest extends TestCase
{
    public function test_the_billing_run_finds_a_payment_whose_callback_was_lost(): void
    {
        Event::fake([PaymentSucceeded::class]);
        $payment = $this->createCustomer()->pay(94900, ['metadata' => ['order_id' => 42]])->payment();
        $this->paidAtTheBank($payment);

        // The customer may still be on the bank's page: leave it alone at first.
        $this->billAt('2026-01-15 10:05');
        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);

        $this->assertSame(1, $this->billAt('2026-01-15 10:15')['reconciled']);
        $this->assertTrue($payment->fresh()->isSucceeded());

        $this->billAt('2026-01-15 10:30');
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);

        // A very late callback changes nothing.
        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'fail']);
        $this->assertTrue($payment->fresh()->isSucceeded());
    }

    public function test_only_a_confirmed_payment_changes_the_status(): void
    {
        Event::fake([PaymentFailed::class]);
        $payment = $this->createCustomer()->pay(5000)->payment();

        // iyzico answers "failed" while the customer is still entering the 3D Secure code.
        $this->gateway->ledger[$payment->idempotency_key] = ChargeResult::failed($payment->idempotency_key, 'INIT_THREEDS', 'Not finished', DeclineType::Soft);
        $this->billAt('2026-01-15 10:15');

        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
        Event::assertNotDispatched(PaymentFailed::class);

        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'success']);
        $this->assertTrue($payment->fresh()->isSucceeded());
    }

    public function test_abandoned_payments_are_looked_up_less_and_less_and_then_dropped(): void
    {
        $gateway = new class extends FakeGateway
        {
            public int $lookups = 0;

            public function findPayment(\CashierCore\Gateway\Data\PaymentLookup $lookup): ?ChargeResult
            {
                $this->lookups++;

                // An unreachable gateway must not cause extra calls.
                throw_if($this->lookups === 2, new RuntimeException('Gateway is down.'));

                return null;
            }
        };
        \CashierCore\Cashier::extend('counting', fn () => $gateway);
        $this->createCustomer()->pay(5000, ['gateway' => 'counting']);

        $start = now();
        for ($minutes = 5; $minutes <= 3 * 24 * 60; $minutes += 5) {
            $this->billAt($start->copy()->addMinutes($minutes)->toDateTimeString());
        }

        $this->assertGreaterThanOrEqual(6, $gateway->lookups);
        $this->assertLessThanOrEqual(10, $gateway->lookups);
    }

    public function test_the_lookup_can_be_turned_off(): void
    {
        config(['cashier.reconcile_unfinished_for_hours' => 0]);
        $payment = $this->createCustomer()->pay(5000)->payment();
        $this->paidAtTheBank($payment);

        $this->billAt('2026-01-15 10:15');

        $this->assertSame(PaymentStatus::RequiresAction, $payment->fresh()->status);
    }

    public function test_a_subscription_checkout_is_activated(): void
    {
        $user = $this->createCustomer();
        $payment = $user->newSubscription('default', 'pro-monthly')->checkout()->payment();
        $this->paidAtTheBank($payment);

        $this->billAt('2026-01-15 10:15');

        $this->assertTrue($user->fresh()->subscribed());
        $this->assertTrue($payment->fresh()->invoice->isPaid());
    }

    public function test_a_card_verification_charge_is_still_refunded(): void
    {
        $payment = $this->createCustomer()->setupPaymentMethod()->payment();
        $this->paidAtTheBank($payment);

        $this->billAt('2026-01-15 10:15');

        $this->assertSame(100, $payment->fresh()->refunded_amount);
    }

    protected function paidAtTheBank(Payment $payment): void
    {
        $this->gateway->ledger[$payment->idempotency_key] = ChargeResult::succeeded($payment->idempotency_key, 'fake_paid', $payment->money());
    }
}
