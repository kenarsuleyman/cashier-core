<?php

namespace CashierCore\Tests\Feature;

use CashierCore\Checkout;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Events\PaymentSucceeded;
use CashierCore\Exceptions\InvalidCustomer;
use CashierCore\Gateway\Data\ChargeResult;
use CashierCore\Gateway\Data\LineItem;
use CashierCore\Gateway\Data\Money;
use CashierCore\Models\Customer;
use CashierCore\Models\Payment;
use CashierCore\Models\PaymentMethod;
use CashierCore\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;

class GuestCheckoutTest extends TestCase
{
    protected const GUEST = [
        'name' => 'Ayşe Nur Demir',
        'email' => 'ayse@example.com',
        'phone' => '+905350000001',
        'identity_number' => '11111111111',
        'address' => 'Moda Cad. No: 5',
        'city' => 'Istanbul',
        'zip_code' => '34710',
    ];

    public function test_a_guest_pays_for_an_order_and_is_refunded(): void
    {
        Event::fake([PaymentSucceeded::class]);

        $payment = Checkout::guest(self::GUEST)->pay(94900, [
            'card' => $this->card(),
            'items' => [
                new LineItem('sku-1', 'Running shoes', Money::of(89900, 'TRY'), physical: true),
                new LineItem('shipping', 'Shipping', Money::of(5000, 'TRY')),
            ],
            'installments' => 3,
            'metadata' => ['order_id' => 42],
            'success_url' => 'https://shop.test/thanks',
        ])->payment();

        $request = $this->gateway->onSessionRequests[0];
        $this->assertSame('Ayşe Nur', $request->customer->firstName);
        $this->assertSame('Demir', $request->customer->lastName);
        $this->assertSame('Moda Cad. No: 5', $request->customer->billingAddress->line1);
        $this->assertSame('Turkey', $request->customer->billingAddress->country);
        $this->assertNotNull($request->customer->ip);
        $this->assertNull($request->customer->gatewayReference);
        $this->assertSame(3, $request->installments);
        $this->assertFalse($request->saveCard);

        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'success'])
            ->assertRedirect('https://shop.test/thanks?payment='.$payment->id.'&success=1');

        $payment->refresh();
        $this->assertTrue($payment->isSucceeded());
        $this->assertTrue($payment->isGuest());
        $this->assertNull($payment->billable);
        $this->assertSame('ayse@example.com', $payment->customerProfile()->email);
        Event::assertDispatched(PaymentSucceeded::class, fn ($event) => $event->payment->metadata === ['order_id' => 42]);

        // Nothing but the payment is stored.
        $this->assertSame(0, Customer::count());
        $this->assertSame(0, PaymentMethod::count());

        $this->assertTrue(Payment::find($payment->id)->refund(5000)->isSucceeded());
        $this->assertSame(89900, $payment->fresh()->refundableAmount());
    }

    public function test_a_guest_can_use_the_hosted_page(): void
    {
        $checkout = Checkout::guest(self::GUEST)->pay(5000);

        $this->assertNull($this->gateway->onSessionRequests[0]->source);
        $this->assertStringStartsWith('https://fake-gateway.test/pay/', $checkout->url());
    }

    public function test_the_pay_link_of_a_guest_payment_works_again_after_a_failure(): void
    {
        $payment = Checkout::guest(self::GUEST)->pay(5000, ['card' => $this->card(), 'installments' => 2])->payment();
        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'fail']);

        $this->get($payment->payUrl())->assertRedirect();

        $retry = Payment::query()->whereKeyNot($payment->id)->firstOrFail();
        $this->assertTrue($retry->isGuest());
        $this->assertSame(2, $retry->installments());
        $this->assertSame($payment->customerProfile()->billableKey, $retry->customerProfile()->billableKey);

        $this->post(route('cashier.callback', ['fake', $retry->id]), ['status' => 'success']);
        $this->get($payment->payUrl())->assertOk()->assertSee('Payment successful');
    }

    public function test_an_unknown_outcome_is_reconciled_for_guests_too(): void
    {
        $payment = Checkout::guest(self::GUEST)->pay(5000)->payment();
        $payment->forceFill(['status' => PaymentStatus::Processing])->save();
        $this->gateway->ledger[$payment->idempotency_key] = ChargeResult::succeeded($payment->idempotency_key, 'fake_paid', $payment->money());

        $this->billAt('2026-01-15 10:10');

        $this->assertTrue($payment->fresh()->isSucceeded());
    }

    public function test_guests_cannot_touch_stored_cards(): void
    {
        $method = $this->customerWithCard()->defaultPaymentMethod();

        foreach ([['payment_method' => $method], ['payment_method' => $method->id], ['save_card' => true]] as $options) {
            try {
                Checkout::guest(self::GUEST)->pay(5000, $options);
                $this->fail('Expected an exception.');
            } catch (InvalidArgumentException) {
                $this->assertSame(0, Payment::count());
            }
        }
    }

    public function test_missing_and_unknown_details_are_rejected(): void
    {
        foreach (['name' => 'first name', 'email' => 'email'] as $key => $label) {
            try {
                Checkout::guest(array_diff_key(self::GUEST, [$key => 1]));
                $this->fail('Expected an exception.');
            } catch (InvalidCustomer $e) {
                $this->assertStringContainsString("Guest is missing the [{$label}]", $e->getMessage());
            }
        }

        $this->expectException(InvalidArgumentException::class);
        Checkout::guest(self::GUEST + ['e_mail' => 'x']);
    }
}
