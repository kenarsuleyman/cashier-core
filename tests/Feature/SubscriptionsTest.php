<?php

namespace CashierCore\Tests\Feature;

use CashierCore\Enums\InvoiceStatus;
use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Events\SubscriptionCanceled;
use CashierCore\Events\SubscriptionCreated;
use CashierCore\Events\SubscriptionRenewed;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Exceptions\InvalidCustomer;
use CashierCore\Exceptions\SubscriptionUpdateFailure;
use CashierCore\Models\Invoice;
use CashierCore\Tests\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

class SubscriptionsTest extends TestCase
{
    public function test_creating_a_subscription_charges_the_first_period(): void
    {
        Event::fake([SubscriptionCreated::class]);
        $user = $this->customerWithCard();

        $subscription = $user->newSubscription('default', 'pro-monthly')->create();

        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertTrue($user->subscribed());
        $this->assertTrue($user->subscribed('default', 'pro-monthly'));
        $this->assertTrue($user->subscribedToProduct('pro'));
        $this->assertFalse($user->subscribed('default', 'basic-monthly'));
        $this->assertSame('2026-02-15 10:00', $subscription->current_period_end->format('Y-m-d H:i'));

        $invoice = $subscription->invoices()->first();
        $this->assertSame(InvoiceStatus::Paid, $invoice->status);
        $this->assertSame(30000, $invoice->total);
        $this->assertSame('subscription_create', $invoice->billing_reason);
        $this->assertMatchesRegularExpression('/^INV-2026-000001$/', $invoice->number);
        $this->gateway->assertCharged(30000);

        Event::assertDispatched(SubscriptionCreated::class);
    }

    public function test_multiple_prices_and_quantities(): void
    {
        $user = $this->customerWithCard();

        $subscription = $user->newSubscription('team', ['pro-monthly', 'seat-monthly' => 5])->create();

        $this->assertTrue($subscription->hasMultiplePrices());
        $this->assertSame(5, $subscription->findItemOrFail('seat-monthly')->quantity);
        $this->gateway->assertCharged(30000 + 5 * 5000);

        $items = $this->gateway->chargeRequests[0]->items;
        $this->assertCount(2, $items);
        $this->assertSame('5 × Seat', $items[1]->name);
    }

    public function test_mismatched_prices_are_rejected(): void
    {
        $user = $this->customerWithCard();

        $this->expectException(SubscriptionUpdateFailure::class);

        $user->newSubscription('default', ['pro-monthly', 'pro-yearly'])->create();
    }

    public function test_a_failed_first_payment_leaves_the_subscription_incomplete(): void
    {
        $user = $this->customerWithCard();
        $this->gateway->declineNext();

        try {
            $user->newSubscription('default', 'pro-monthly')->create();
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $subscription = $user->subscription();
            $this->assertSame(SubscriptionStatus::Incomplete, $subscription->status);
            $this->assertFalse($user->subscribed());
            $this->assertTrue($user->hasIncompletePayment());
            $this->assertStringContainsString('/cashier/invoices/', $subscription->latestInvoice()->payUrl());
        }

        // The billing run does not charge incomplete subscriptions off-session...
        $this->billAt('2026-01-15 12:00');
        $this->gateway->assertChargeAttempts(1);

        // ...and expires them after 23 hours.
        $this->billAt('2026-01-16 10:00');
        $this->assertSame(SubscriptionStatus::IncompleteExpired, $user->subscription()->fresh()->status);
        $this->assertSame(InvoiceStatus::Void, $user->subscription()->latestInvoice() ?? Invoice::first()->status);
    }

    public function test_creating_without_a_card_requires_a_trial(): void
    {
        $this->expectException(InvalidCustomer::class);

        $this->createCustomer()->newSubscription('default', 'pro-monthly')->create();
    }

    public function test_trial_then_first_charge_at_trial_end(): void
    {
        $user = $this->customerWithCard();

        $subscription = $user->newSubscription('default', 'trial-monthly')->create();

        $this->assertSame(SubscriptionStatus::Trialing, $subscription->status);
        $this->assertTrue($subscription->onTrial());
        $this->assertTrue($user->onTrial('default'));
        $this->gateway->assertNothingCharged();
        $this->assertSame('2026-01-29', $subscription->trial_ends_at->toDateString());

        $this->billAt('2026-01-29 10:00');

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertSame('2026-02-28', $subscription->current_period_end->toDateString());
        $this->gateway->assertCharged(10000);
    }

    public function test_trial_without_a_card_is_canceled_at_trial_end(): void
    {
        Event::fake([SubscriptionCanceled::class]);
        $user = $this->createCustomer();

        $subscription = $user->newSubscription('default', 'pro-monthly')->trialDays(7)->create();
        $this->assertTrue($user->subscribed());

        $this->billAt('2026-01-22 10:00');

        $this->assertSame(SubscriptionStatus::Canceled, $subscription->fresh()->status);
        $this->assertFalse($user->fresh()->subscribed());
        Event::assertDispatched(SubscriptionCanceled::class);
    }

    public function test_renewals_are_charged_once_per_period(): void
    {
        Event::fake([SubscriptionRenewed::class]);
        $user = $this->customerWithCard();
        $subscription = $user->newSubscription('default', 'basic-monthly')->create();

        $this->billAt('2026-02-15 10:00');
        $this->billAt('2026-02-15 10:05');
        $this->billAt('2026-02-20 00:00');

        $this->gateway->assertCharged(10000, times: 2);
        $this->assertSame(2, $subscription->invoices()->count());
        $this->assertSame('2026-03-15', $subscription->fresh()->current_period_end->toDateString());
        Event::assertDispatchedTimes(SubscriptionRenewed::class, 1);

        // A long outage catches up one period per run, never twice the same period.
        $this->billAt('2026-05-20 00:00');
        $this->billAt('2026-05-20 00:05');
        $this->billAt('2026-05-20 00:10');
        $this->assertSame(5, $subscription->invoices()->count());
        $this->assertSame(5, $subscription->invoices()->where('status', InvoiceStatus::Paid)->count());
    }

    public function test_cancel_keeps_access_until_period_end_and_can_resume(): void
    {
        $user = $this->customerWithCard();
        $subscription = $user->newSubscription('default', 'basic-monthly')->create();

        $subscription->cancel();

        $this->assertTrue($subscription->onGracePeriod());
        $this->assertTrue($subscription->valid());
        $this->assertTrue($user->fresh()->subscribed());

        $subscription->resume();
        $this->assertNull($subscription->fresh()->ends_at);

        $subscription->cancel();
        $this->billAt('2026-02-15 10:00');

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Canceled, $subscription->status);
        $this->assertTrue($subscription->ended());
        $this->assertFalse($user->fresh()->subscribed());
        $this->gateway->assertCharged(10000, times: 1);
    }

    public function test_cancel_now(): void
    {
        $user = $this->customerWithCard();
        $subscription = $user->newSubscription('default', 'basic-monthly')->create();

        $subscription->cancelNow();

        $this->assertTrue($subscription->ended());
        $this->assertFalse($user->fresh()->subscribed());

        $this->expectException(SubscriptionUpdateFailure::class);
        $subscription->resume();
    }

    public function test_checkout_creates_an_incomplete_subscription_activated_by_the_callback(): void
    {
        $user = $this->createCustomer();

        $checkout = $user->newSubscription('default', 'pro-monthly')->checkout([
            'success_url' => 'https://shop.test/welcome',
        ]);

        $subscription = $user->subscription();
        $this->assertSame(SubscriptionStatus::Incomplete, $subscription->status);
        $this->assertTrue($this->gateway->onSessionRequests[0]->saveCard);
        $this->assertTrue($this->gateway->onSessionRequests[0]->recurring);

        $this->post(route('cashier.callback', ['fake', $checkout->payment()->id]), ['status' => 'success'])
            ->assertRedirect();

        $subscription->refresh();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertNotNull($subscription->payment_method_id);
        $this->assertTrue($user->fresh()->hasDefaultPaymentMethod());

        // Renewals then charge the saved card off-session.
        $this->billAt('2026-02-15 10:00');
        $this->gateway->assertCharged(30000, times: 2);
        $this->assertCount(1, $this->gateway->chargeRequests);
        $this->assertSame($subscription->payment_method_id, $subscription->payments()->first()->payment_method_id);
    }

    public function test_a_card_reported_only_by_the_webhook_is_attached_after_the_callback(): void
    {
        $user = $this->createCustomer();
        $checkout = $user->newSubscription('default', 'pro-monthly')->checkout();
        $payment = $checkout->payment();

        // The customer comes back first: paid, but the gateway has not said which card it stored.
        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'success', 'card' => 'later']);

        $subscription = $user->subscription();
        $this->assertSame(SubscriptionStatus::Active, $subscription->status);
        $this->assertNull($subscription->payment_method_id);

        $card = ['gateway' => 'fake', 'customerReference' => 'cus_late', 'token' => 'card_late', 'brand' => 'MASTER_CARD', 'lastFour' => '0008'];
        $this->postJson(route('cashier.webhook', 'fake'), [
            'type' => 'payment_succeeded', 'idempotency_key' => $payment->idempotency_key, 'saved_card' => $card,
        ], ['X-Fake-Signature' => 'valid'])->assertOk();

        $method = $user->fresh()->defaultPaymentMethod();
        $this->assertSame('card_late', $method->token);
        $this->assertSame('cus_late', $user->cashierCustomer('fake')->reference);
        $this->assertSame($method->id, $payment->fresh()->payment_method_id);
        $this->assertSame($method->id, $subscription->fresh()->payment_method_id);

        // A repeated webhook changes nothing.
        $this->postJson(route('cashier.webhook', 'fake'), [
            'type' => 'payment_succeeded', 'idempotency_key' => $payment->idempotency_key, 'saved_card' => ['token' => 'other'] + $card,
        ], ['X-Fake-Signature' => 'valid'])->assertOk();
        $this->assertCount(1, $user->fresh()->paymentMethods);
    }

    public function test_billing_anchor_prorates_the_first_period(): void
    {
        $user = $this->customerWithCard();

        // Now is 15 Jan 13:00 Istanbul: 16 days 11 hours of the 31-day period 1 Jan → 1 Feb remain.
        $subscription = $user->newSubscription('default', 'pro-monthly')
            ->anchorBillingCycleOn(Carbon::parse('2026-02-01 00:00', 'Europe/Istanbul'))
            ->create();

        $this->assertSame('2026-01-31 21:00', $subscription->current_period_end->format('Y-m-d H:i'));
        $first = $subscription->invoices()->first();
        $this->assertSame(15927, $first->total); // round(30000 × 16.4583 / 31)

        $this->billAt('2026-02-01 00:00');
        $this->assertSame(30000, $subscription->invoices()->first()->total);
        $this->assertSame('2026-02-28 21:00', $subscription->fresh()->current_period_end->format('Y-m-d H:i'));
    }

    public function test_pause_and_resume(): void
    {
        $user = $this->customerWithCard();
        $subscription = $user->newSubscription('default', 'basic-monthly')->create();

        $subscription->pause();
        $this->assertFalse($subscription->valid());

        // Paused subscriptions are not renewed.
        $this->billAt('2026-03-01 10:00');
        $this->gateway->assertChargeAttempts(1);

        $subscription->unpause();

        $subscription->refresh();
        $this->assertTrue($subscription->active());
        $this->assertSame('2026-04-01 10:00', $subscription->current_period_end->format('Y-m-d H:i'));
        $this->gateway->assertCharged(10000, times: 2);
    }
}
