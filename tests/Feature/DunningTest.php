<?php

namespace CashierCore\Tests\Feature;

use CashierCore\Enums\DeclineType;
use CashierCore\Enums\InvoiceStatus;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Events\PaymentActionRequired;
use CashierCore\Events\SubscriptionPaymentFailed;
use CashierCore\Models\Payment;
use CashierCore\Tests\TestCase;
use Illuminate\Support\Facades\Event;

class DunningTest extends TestCase
{
    protected function subscribed()
    {
        $user = $this->customerWithCard();
        $subscription = $user->newSubscription('default', 'basic-monthly')->create();

        return [$user, $subscription];
    }

    public function test_soft_declines_are_retried_on_day_1_3_5_then_canceled(): void
    {
        Event::fake([SubscriptionPaymentFailed::class]);
        [$user, $subscription] = $this->subscribed();

        $this->gateway->declineNext()->declineNext()->declineNext()->declineNext();

        $this->billAt('2026-02-15 10:00');
        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->status);
        $this->assertFalse($user->fresh()->subscribed());
        $invoice = $subscription->invoices()->first();
        $this->assertSame('2026-02-16 10:00', $invoice->next_payment_attempt_at->format('Y-m-d H:i'));

        $this->billAt('2026-02-16 09:59');
        $this->gateway->assertChargeAttempts(2); // first payment + first renewal attempt

        $this->billAt('2026-02-16 10:00');
        $this->assertSame('2026-02-18 10:00', $invoice->fresh()->next_payment_attempt_at->format('Y-m-d H:i'));

        $this->billAt('2026-02-18 10:00');
        $this->assertSame('2026-02-20 10:00', $invoice->fresh()->next_payment_attempt_at->format('Y-m-d H:i'));

        $this->billAt('2026-02-20 10:00');
        $this->assertNull($invoice->fresh()->next_payment_attempt_at);
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->fresh()->status);
        $this->gateway->assertChargeAttempts(5);

        // Deadline: first failure + 5 days + 1.
        $this->billAt('2026-02-21 10:01');
        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Canceled, $subscription->status);
        $this->assertSame(InvoiceStatus::Uncollectible, $invoice->fresh()->status);

        Event::assertDispatchedTimes(SubscriptionPaymentFailed::class, 4);
    }

    public function test_a_retry_that_succeeds_reactivates_the_subscription(): void
    {
        [$user, $subscription] = $this->subscribed();
        $this->gateway->declineNext();

        $this->billAt('2026-02-15 10:00');
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->fresh()->status);

        $this->billAt('2026-02-16 10:00');
        $this->assertSame(SubscriptionStatus::Active, $subscription->fresh()->status);
        $this->assertTrue($subscription->invoices()->first()->isPaid());
        $this->gateway->assertCharged(10000, times: 2);
    }

    public function test_hard_declines_wait_for_a_new_card(): void
    {
        [$user, $subscription] = $this->subscribed();
        $this->gateway->declineNext('stolen_card', DeclineType::Hard);

        $this->billAt('2026-02-15 10:00');
        $this->billAt('2026-02-16 10:00');
        $this->billAt('2026-02-18 10:00');

        $this->gateway->assertChargeAttempts(2);
        $this->assertNull($subscription->invoices()->first()->next_payment_attempt_at);

        // The customer adds a new card: the outstanding invoice is retried on the next run.
        $card = $user->addPaymentMethod($this->card('4508034508034509'));
        $subscription->updatePaymentMethod($card);

        $this->billAt('2026-02-18 10:05');
        $this->assertSame(SubscriptionStatus::Active, $subscription->fresh()->status);
        $this->assertSame($card->id, Payment::query()->latest('created_at')->first()->payment_method_id);
    }

    public function test_authentication_required_renewals_notify_and_can_be_paid_on_the_pay_page(): void
    {
        Event::fake([PaymentActionRequired::class]);
        [$user, $subscription] = $this->subscribed();
        $this->gateway->requireActionNext();

        $this->billAt('2026-02-15 10:00');

        Event::assertDispatched(PaymentActionRequired::class);
        $invoice = $subscription->invoices()->first();
        $this->assertNull($invoice->next_payment_attempt_at);
        $this->assertSame(SubscriptionStatus::PastDue, $subscription->fresh()->status);

        // The customer opens the signed pay page: 3DS with the stored card.
        $response = $this->get($invoice->payUrl(['success_url' => 'https://shop.test/billing']));
        $response->assertRedirect();
        $request = end($this->gateway->onSessionRequests);
        $this->assertInstanceOf(\CashierCore\Gateway\Data\CardToken::class, $request->source);

        $payment = Payment::query()->where('status', PaymentStatus::RequiresAction)->firstOrFail();
        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'success'])
            ->assertRedirect('https://shop.test/billing?payment='.$payment->id.'&success=1');

        $this->assertSame(SubscriptionStatus::Active, $subscription->fresh()->status);
        $this->assertTrue($invoice->fresh()->isPaid());
    }

    public function test_pay_page_links_must_be_signed(): void
    {
        [$user, $subscription] = $this->subscribed();

        $this->get(route('cashier.invoices.pay', $subscription->invoices()->first()))->assertForbidden();
    }

    public function test_timeouts_are_reconciled_without_charging_twice(): void
    {
        [$user, $subscription] = $this->subscribed();
        $this->gateway->timeoutNext(actuallyCharged: true);

        $this->billAt('2026-02-15 10:00');
        $payment = Payment::query()->where('status', PaymentStatus::Processing)->firstOrFail();

        // Not retried while unknown, even though the invoice is still open.
        $this->billAt('2026-02-15 10:01');
        $this->gateway->assertChargeAttempts(2);

        // After 2 minutes the reconciler finds the charge at the gateway.
        $this->billAt('2026-02-15 10:03');
        $this->assertTrue($payment->fresh()->isSucceeded());
        $this->assertTrue($subscription->invoices()->first()->isPaid());
        $this->assertSame(SubscriptionStatus::Active, $subscription->fresh()->status);
        $this->gateway->assertChargeAttempts(2);
    }

    public function test_timeouts_the_gateway_never_saw_are_retried_with_a_new_key(): void
    {
        [$user, $subscription] = $this->subscribed();
        $this->gateway->timeoutNext(actuallyCharged: false);

        $this->billAt('2026-02-15 10:00');
        $first = Payment::query()->where('status', PaymentStatus::Processing)->firstOrFail();

        $this->billAt('2026-02-15 10:05');
        $this->assertTrue($first->fresh()->isProcessing());

        // After 15 minutes without a record: failed (soft), retried by dunning with a new key.
        $this->billAt('2026-02-15 10:16');
        $this->assertSame('no_record', $first->fresh()->failure_code);

        $this->billAt('2026-02-16 10:00');
        $this->assertTrue($subscription->invoices()->first()->isPaid());
        $this->gateway->assertCharged(10000, times: 2);

        $keys = Payment::query()->pluck('idempotency_key');
        $this->assertSame($keys->count(), $keys->unique()->count());
    }

    public function test_retry_payment_manually(): void
    {
        [$user, $subscription] = $this->subscribed();
        $this->gateway->declineNext();

        $this->billAt('2026-02-15 10:00');
        $payment = $subscription->retryPayment();

        $this->assertTrue($payment->isSucceeded());
        $this->assertSame(SubscriptionStatus::Active, $subscription->fresh()->status);
    }

    public function test_health_command(): void
    {
        $this->artisan('cashier:health')->assertFailed();

        [$user, $subscription] = $this->subscribed();
        $this->artisan('cashier:bill')->assertSuccessful();
        $this->artisan('cashier:health')->assertSuccessful();

        // Two hours later nothing ran and a renewal is overdue.
        \Illuminate\Support\Carbon::setTestNow('2026-02-15 12:00:00');
        $this->artisan('cashier:health')->expectsOutputToContain('overdue')->assertFailed();
    }
}
