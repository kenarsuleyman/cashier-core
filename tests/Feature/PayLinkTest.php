<?php

namespace CashierCore\Tests\Feature;

use CashierCore\Enums\PaymentStatus;
use CashierCore\Events\PaymentSucceeded;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Models\Payment;
use CashierCore\Tests\Fixtures\User;
use CashierCore\Tests\TestCase;
use Illuminate\Support\Facades\Event;

/**
 * A pay link must never lead to a second payment for something already paid, or possibly paid.
 */
class PayLinkTest extends TestCase
{
    public function test_a_link_that_was_already_paid_shows_the_payment(): void
    {
        $user = $this->customerWithCard();
        $original = $this->chargeNeedingAction($user);

        $this->get($original->payUrl())->assertRedirect();
        $retry = $this->lastAttempt($user);
        $this->post(route('cashier.callback', ['fake', $retry->id]), ['status' => 'success']);

        $this->get($original->payUrl())->assertOk()->assertSee('Payment successful');
        $this->get($retry->payUrl())->assertOk()->assertSee('Payment successful');

        $this->assertCount(1, $this->gateway->onSessionRequests);
    }

    public function test_the_links_of_all_attempts_know_about_each_other(): void
    {
        $user = $this->customerWithCard();
        $original = $this->chargeNeedingAction($user);

        $this->get($original->payUrl());
        $second = $this->lastAttempt($user);
        $this->post(route('cashier.callback', ['fake', $second->id]), ['status' => 'fail']);

        // A failed attempt may be repeated, also from its own link.
        $this->get($second->payUrl())->assertRedirect();
        $third = $this->lastAttempt($user);
        $this->assertNotSame($second->id, $third->id);
        $this->post(route('cashier.callback', ['fake', $third->id]), ['status' => 'success']);

        foreach ([$original, $second, $third] as $payment) {
            $this->get($payment->payUrl())->assertOk()->assertSee('Payment successful');
        }

        $this->assertCount(2, $this->gateway->onSessionRequests);
    }

    public function test_the_link_of_a_payment_with_an_unknown_outcome_waits(): void
    {
        $user = $this->customerWithCard();
        $this->gateway->timeoutNext(actuallyCharged: true);

        try {
            $user->charge(5000);
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $payment = $e->payment;
        }

        $this->assertSame(PaymentStatus::Processing, $payment->fresh()->status);
        $this->get($payment->payUrl())->assertOk()->assertSee('Payment is being checked');
        $this->assertCount(0, $this->gateway->onSessionRequests);
    }

    public function test_an_attempt_paid_without_a_callback_is_found_before_a_new_one_starts(): void
    {
        Event::fake([PaymentSucceeded::class]);
        $user = $this->customerWithCard();
        $original = $this->chargeNeedingAction($user);

        $this->get($original->payUrl());
        $attempt = $this->lastAttempt($user);

        // The customer paid at the bank, but the callback never reached us.
        $this->gateway->ledger[$attempt->idempotency_key] = ChargeResult::succeeded($attempt->idempotency_key, 'fake_paid', $attempt->money());

        $this->get($original->payUrl())->assertOk()->assertSee('Payment successful');

        $this->assertSame(PaymentStatus::Succeeded, $attempt->fresh()->status);
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
        $this->assertCount(1, $this->gateway->onSessionRequests);
    }

    public function test_an_abandoned_attempt_can_be_started_again(): void
    {
        $user = $this->customerWithCard();
        $original = $this->chargeNeedingAction($user);

        $this->get($original->payUrl())->assertRedirect();
        $this->get($original->payUrl())->assertRedirect();

        $this->assertCount(2, $this->gateway->onSessionRequests);
    }

    public function test_an_invoice_link_waits_while_a_charge_has_an_unknown_outcome(): void
    {
        $user = $this->customerWithCard();
        $subscription = $user->newSubscription('default', 'pro-monthly')->create();
        $this->gateway->timeoutNext(actuallyCharged: true);
        $this->billAt('2026-02-15 10:05');

        $invoice = $subscription->fresh()->latestInvoice();
        $this->assertTrue($invoice->isOpen());

        $this->get($invoice->payUrl())->assertOk()->assertSee('Payment is being checked');
        $this->assertCount(0, $this->gateway->onSessionRequests);

        // Once reconciled the invoice is paid, and the link says so.
        $this->billAt('2026-02-15 10:10');
        $this->get($invoice->payUrl())->assertOk()->assertSee('Payment successful');
    }

    public function test_the_link_of_a_failed_payment_shows_an_invoice_paid_later(): void
    {
        $user = $this->customerWithCard();
        $subscription = $user->newSubscription('default', 'pro-monthly')->create();
        $this->gateway->declineNext();
        $this->billAt('2026-02-15 10:05');

        $invoice = $subscription->fresh()->latestInvoice();
        $failed = $invoice->payments()->first();
        $invoice->pay();

        $this->get($failed->payUrl())->assertOk()->assertSee('Invoice paid');
    }

    protected function chargeNeedingAction(User $user): Payment
    {
        $this->gateway->requireActionNext();

        try {
            $user->charge(90000);
        } catch (IncompletePayment $e) {
            return $e->payment;
        }

        $this->fail('Expected an exception.');
    }

    protected function lastAttempt(User $user): Payment
    {
        return $user->payments()->where('off_session', false)->reorder()->orderByDesc('id')->firstOrFail();
    }
}
