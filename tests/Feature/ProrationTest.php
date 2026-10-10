<?php

namespace CashierCore\Tests\Feature;

use CashierCore\Enums\SubscriptionStatus;
use CashierCore\Exceptions\SubscriptionUpdateFailure;
use CashierCore\Models\InvoiceLine;
use CashierCore\Tests\TestCase;
use Illuminate\Support\Carbon;

/**
 * Periods here are 15 Jan 10:00 → 15 Feb 10:00 (31 days). Changes happen on 30 Jan 22:00,
 * leaving 15 days and 12 hours: exactly half of the period. (Rounding is covered by unit tests.)
 */
class ProrationTest extends TestCase
{
    protected function subscribed(string|array $prices = 'basic-monthly')
    {
        $user = $this->customerWithCard();
        $subscription = $user->newSubscription('default', $prices)->create();
        Carbon::setTestNow('2026-01-30 22:00:00');

        return [$user, $subscription];
    }

    public function test_upgrade_prorations_are_added_to_the_next_invoice(): void
    {
        [$user, $subscription] = $this->subscribed();

        $subscription->swap('pro-monthly');

        $this->assertTrue($subscription->fresh()->hasPrice('pro-monthly'));
        $this->assertSame(30000, $subscription->fresh()->items->first()->unit_amount);

        $lines = InvoiceLine::query()->pending()->orderBy('id')->get();
        $this->assertSame([-5000, 15000], $lines->pluck('amount')->all()); // half of 10000 and of 30000
        $this->assertStringStartsWith('Unused time on 1 × Basic after 31.01.2026', $lines[0]->description);
        $this->assertStringStartsWith('Remaining time on 1 × Pro after 31.01.2026', $lines[1]->description);

        $preview = $subscription->fresh()->upcomingInvoice();
        $this->assertSame(30000 - 5000 + 15000, $preview->total);

        $this->billAt('2026-02-15 10:00');
        $invoice = $subscription->invoices()->first();
        $this->assertSame(40000, $invoice->total);
        $this->assertTrue($invoice->isPaid());
        $this->assertSame(0, InvoiceLine::query()->pending()->count());
        $this->gateway->assertCharged(40000);

        // Basket items stay positive and add up (FakeGateway asserts it on every charge).
        $this->assertCount(2, end($this->gateway->chargeRequests)->items);
    }

    public function test_swap_and_invoice_charges_the_difference_now(): void
    {
        [$user, $subscription] = $this->subscribed();

        $subscription->swapAndInvoice('pro-monthly');

        $invoice = $subscription->invoices()->first();
        $this->assertSame('subscription_update', $invoice->billing_reason);
        $this->assertSame(15000 - 5000, $invoice->total);
        $this->assertTrue($invoice->isPaid());
        // The first Basic payment and the upgrade difference are both 10000.
        $this->gateway->assertCharged(10000, times: 2);

        $this->billAt('2026-02-15 10:00');
        $this->gateway->assertCharged(30000);
    }

    public function test_downgrades_become_a_credit_on_the_next_invoice(): void
    {
        [$user, $subscription] = $this->subscribed('pro-monthly');

        $subscription->swapAndInvoice('basic-monthly');

        // -15000 + 5000 = -10000: nothing to charge, credited to the balance.
        $this->assertSame(-10000, $user->rawBalance());
        $this->gateway->assertChargeAttempts(1);

        // The February renewal (10000) is paid entirely from the credit.
        $this->billAt('2026-02-15 10:00');
        $invoice = $subscription->invoices()->first();
        $this->assertSame(10000, $invoice->total);
        $this->assertSame(0, $invoice->amount_due);
        $this->assertTrue($invoice->isPaid());
        $this->assertSame(0, $user->rawBalance());
        $this->gateway->assertChargeAttempts(1);

        $this->billAt('2026-03-15 10:00');
        $this->assertSame(10000, $subscription->invoices()->first()->amount_due);
        $this->gateway->assertCharged(10000);
    }

    public function test_quantity_changes_are_prorated(): void
    {
        [$user, $subscription] = $this->subscribed(['seat-monthly' => 2]);

        $subscription->incrementQuantity(3);

        $this->assertSame(5, $subscription->fresh()->quantity());
        $this->assertSame([-5000, 12500], InvoiceLine::query()->pending()->orderBy('id')->pluck('amount')->all());

        $subscription->noProrate()->decrementQuantity(1);
        $this->assertSame(4, $subscription->fresh()->quantity());
        $this->assertSame(2, InvoiceLine::query()->pending()->count());
    }

    public function test_increment_and_invoice(): void
    {
        [$user, $subscription] = $this->subscribed(['seat-monthly' => 2]);

        $subscription->incrementAndInvoice();

        // 2 → 3 seats for half the period: -5000 + 7500.
        $this->gateway->assertCharged(2500);
    }

    public function test_adding_and_removing_prices(): void
    {
        [$user, $subscription] = $this->subscribed('pro-monthly');

        $subscription->addPrice('seat-monthly', 2);
        $this->assertTrue($subscription->fresh()->hasMultiplePrices());
        $this->assertSame([5000], InvoiceLine::query()->pending()->pluck('amount')->all());

        $subscription->fresh()->removePrice('seat-monthly');
        $this->assertTrue($subscription->fresh()->hasSinglePrice());

        $this->expectException(SubscriptionUpdateFailure::class);
        $subscription->fresh()->removePrice('pro-monthly');
    }

    public function test_changing_the_interval_starts_a_new_cycle_now(): void
    {
        [$user, $subscription] = $this->subscribed('pro-monthly');

        $subscription->swap('pro-yearly');

        $subscription->refresh();
        $this->assertSame('year', $subscription->interval->value);
        $this->assertSame('2026-01-30 22:00', $subscription->current_period_start->format('Y-m-d H:i'));
        $this->assertSame('2027-01-30 22:00', $subscription->current_period_end->format('Y-m-d H:i'));

        // Credit for unused monthly time, full yearly price, charged now.
        $invoice = $subscription->invoices()->first();
        $this->assertSame(300000 - 15000, $invoice->total);
        $this->gateway->assertCharged(285000);
    }

    public function test_swaps_on_trial_do_not_prorate(): void
    {
        $user = $this->customerWithCard();
        $subscription = $user->newSubscription('default', 'trial-monthly')->create();

        $subscription->swap('pro-monthly');

        $this->assertSame(0, InvoiceLine::query()->pending()->count());
        $this->assertSame(SubscriptionStatus::Trialing, $subscription->fresh()->status);

        $this->billAt('2026-01-29 10:00');
        $this->gateway->assertCharged(30000);
    }

    public function test_end_and_extend_trial(): void
    {
        $user = $this->customerWithCard();
        $subscription = $user->newSubscription('default', 'trial-monthly')->create();

        $subscription->extendTrial(Carbon::parse('2026-02-20 10:00'));
        $this->billAt('2026-01-29 10:00');
        $this->gateway->assertNothingCharged();

        $subscription->fresh()->endTrial();
        $this->gateway->assertCharged(10000);
        $this->assertSame(SubscriptionStatus::Active, $subscription->fresh()->status);
        $this->assertSame('2026-02-28 10:00', $subscription->fresh()->current_period_end->format('Y-m-d H:i'));
    }

    public function test_swapping_an_incomplete_subscription_is_refused(): void
    {
        $user = $this->customerWithCard();
        $this->gateway->declineNext();

        try {
            $user->newSubscription('default', 'basic-monthly')->create();
        } catch (\Throwable) {
        }

        $this->expectException(SubscriptionUpdateFailure::class);
        $user->subscription()->swap('pro-monthly');
    }
}
