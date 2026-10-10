<?php

namespace CashierCore\Tests\Feature;

use CashierCore\Contracts\InvoiceIssuer;
use CashierCore\Exceptions\InvalidCoupon;
use CashierCore\Models\Coupon;
use CashierCore\Models\Invoice;
use CashierCore\Tests\TestCase;

class CouponsAndReceiptsTest extends TestCase
{
    public function test_percentage_coupon_for_three_cycles(): void
    {
        Coupon::create(['code' => 'LAUNCH20', 'name' => 'Launch', 'percent_off' => 20, 'duration' => 'repeating', 'duration_in_cycles' => 3]);
        $user = $this->customerWithCard();

        $subscription = $user->newSubscription('default', 'pro-monthly')->withCoupon('LAUNCH20')->create();

        $first = $subscription->invoices()->first();
        $this->assertSame(30000, $first->subtotal);
        $this->assertSame(6000, $first->discount_total);
        $this->assertSame(24000, $first->total);
        $this->gateway->assertCharged(24000);

        $this->billAt('2026-02-15 10:00');
        $this->billAt('2026-03-15 10:00');
        $this->billAt('2026-04-15 10:00');

        $this->gateway->assertCharged(24000, times: 3);
        $this->gateway->assertCharged(30000, times: 1);
        $this->assertNull($subscription->fresh()->discount());
        $this->assertSame(1, Coupon::first()->times_redeemed);
    }

    public function test_fixed_amount_customer_coupon_once(): void
    {
        Coupon::create(['code' => 'WELCOME', 'name' => 'Welcome', 'amount_off' => 5000, 'currency' => 'TRY', 'duration' => 'once']);
        $user = $this->customerWithCard();
        $user->applyCoupon('WELCOME');

        $user->newSubscription('default', ['basic-monthly', 'seat-monthly' => 2])->create();

        // 5000 off 20000, spread over the basket lines; the gateway still gets positive items adding up.
        $this->gateway->assertCharged(15000);
        $items = $this->gateway->chargeRequests[0]->items;
        $this->assertSame([7500, 7500], array_map(fn ($item) => $item->amount->amount, $items));

        $this->billAt('2026-02-15 10:00');
        $this->gateway->assertCharged(20000);
    }

    public function test_coupon_validation(): void
    {
        Coupon::create(['code' => 'ONE', 'name' => 'One', 'percent_off' => 10, 'max_redemptions' => 1]);
        $this->createCustomer()->applyCoupon('ONE');

        $this->expectException(InvalidCoupon::class);
        $this->createCustomer(['email' => 'b@example.com'])->applyCoupon('ONE');
    }

    public function test_receipt_pdf_and_tax_breakdown(): void
    {
        config(['cashier-prices.kdv-monthly' => ['product' => 'kdv', 'name' => 'KDV dahil plan', 'amount' => 12000, 'interval' => 'month', 'tax_rate' => 20]]);
        app(\CashierCore\Contracts\PriceRepository::class)->register([]);

        $user = $this->customerWithCard();
        $user->newSubscription('default', 'kdv-monthly')->create();

        $invoice = Invoice::first();
        $this->assertSame(2000, $invoice->tax_total); // 12000 includes 20% KDV

        $html = $invoice->view(['vendor' => 'Nexexpoship', 'vatNumber' => '1234567890'])->render();
        $this->assertStringContainsString('INV-2026-000001', $html);
        $this->assertStringContainsString('Ahmet Yılmaz', $html);
        $this->assertStringContainsString('KDV dahil plan', $html);

        $response = $invoice->download(['vendor' => 'Nexexpoship']);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertStringContainsString('INV-2026-000001.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_invoice_issuer_hook_is_called_for_paid_invoices(): void
    {
        $issued = [];
        $this->app->instance(InvoiceIssuer::class, new class($issued) implements InvoiceIssuer
        {
            public function __construct(public array &$issued)
            {
            }

            public function issue(Invoice $invoice): void
            {
                $this->issued[] = $invoice->number;
            }
        });

        $this->customerWithCard()->newSubscription('default', 'basic-monthly')->create();

        $this->assertSame(['INV-2026-000001'], $issued);
    }

    public function test_tabs_and_invoice_for(): void
    {
        $user = $this->customerWithCard();
        $user->tab('Setup fee', 2500);
        $user->tab('Training', 7500);

        $invoice = $user->invoice();

        $this->assertTrue($invoice->isPaid());
        $this->assertSame(10000, $invoice->total);
        $this->gateway->assertCharged(10000);

        $invoice = $user->invoiceFor('Consulting', 50000);
        $this->assertSame(50000, $invoice->total);
        $this->assertCount(2, $user->invoices());
    }
}
