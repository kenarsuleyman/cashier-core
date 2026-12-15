<?php

namespace CashierCore\Tests\Feature;

use CashierCore\Enums\DeclineType;
use CashierCore\Enums\PaymentStatus;
use CashierCore\Events\PaymentRefunded;
use CashierCore\Events\PaymentSucceeded;
use CashierCore\Exceptions\IncompletePayment;
use CashierCore\Exceptions\InvalidCustomer;
use CashierCore\Gateway\Data\LineItem;
use CashierCore\Gateway\Data\Money;
use CashierCore\Models\Payment;
use CashierCore\Tests\TestCase;
use Illuminate\Support\Facades\Event;

class PaymentsTest extends TestCase
{
    public function test_cards_are_stored_and_the_first_one_becomes_default(): void
    {
        $user = $this->createCustomer();

        $first = $user->addPaymentMethod($this->card('5528790000000008'));
        $second = $user->addPaymentMethod($this->card('4508034508034509'), default: false);

        $this->assertTrue($first->is_default);
        $this->assertFalse($second->is_default);
        $this->assertSame('0008', $user->fresh()->pm_last_four);
        $this->assertSame('MASTER_CARD', $user->fresh()->pm_type);
        $this->assertCount(2, $user->paymentMethods()->get());
        $this->assertNotNull($user->cashierCustomer()->reference);

        $user->updateDefaultPaymentMethod($second);
        $this->assertTrue($second->fresh()->is_default);
        $this->assertFalse($first->fresh()->is_default);

        $user->deletePaymentMethod($second);
        $this->assertTrue($first->fresh()->is_default);
        $this->assertCount(1, $this->gateway->cards);
    }

    public function test_one_off_charge(): void
    {
        Event::fake([PaymentSucceeded::class]);
        $user = $this->customerWithCard();

        $payment = $user->charge(4950, options: ['description' => 'Extra storage']);

        $this->assertTrue($payment->isSucceeded());
        $this->assertSame(4950, $payment->amount);
        $this->assertSame('TRY', $payment->currency);
        $this->assertNotNull($payment->gateway_payment_id);
        $this->gateway->assertCharged(4950);

        $request = $this->gateway->chargeRequests[0];
        $this->assertSame('Extra storage', $request->items[0]->name);
        $this->assertSame('74300864791', $request->customer->identityNumber);
        $this->assertSame('Istanbul', $request->customer->billingAddress->city);

        Event::assertDispatched(PaymentSucceeded::class);
    }

    public function test_declined_charge_throws_incomplete_payment(): void
    {
        $user = $this->customerWithCard();
        $this->gateway->declineNext('10051', DeclineType::Soft, 'Insufficient funds');

        try {
            $user->charge(4950);
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $this->assertSame(PaymentStatus::Failed, $e->payment->status);
            $this->assertSame('10051', $e->payment->failure_code);
            $this->assertFalse($e->requiresAction());
        }
    }

    public function test_one_off_charge_passes_installments_to_the_gateway(): void
    {
        $user = $this->customerWithCard();

        $user->charge(90000, options: ['installments' => 3]);
        $user->charge(4950);

        $this->assertSame(3, $this->gateway->chargeRequests[0]->installments);
        $this->assertSame(1, $this->gateway->chargeRequests[1]->installments);
    }

    public function test_shop_order_is_paid_without_a_subscription(): void
    {
        $paid = [];
        Event::listen(PaymentSucceeded::class, function (PaymentSucceeded $event) use (&$paid) {
            $paid[] = $event->payment->metadata['order_id'] ?? null;
        });

        $payment = $this->createCustomer()->pay(94900, [
            'items' => [
                new LineItem('sku-1', 'Running shoes', Money::of(89900, 'TRY'), category: 'Shoes', physical: true),
                new LineItem('shipping', 'Shipping', Money::of(5000, 'TRY'), category: 'Shipping'),
            ],
            'installments' => 3,
            'metadata' => ['order_id' => 42],
            'success_url' => 'https://shop.test/thanks',
        ])->payment();

        $request = $this->gateway->onSessionRequests[0];
        $this->assertSame(3, $request->installments);
        $this->assertSame(['Running shoes', 'Shipping'], array_map(fn ($item) => $item->name, $request->items));
        $this->assertFalse($request->recurring);
        $this->assertFalse($payment->save_card);

        // The callback may arrive twice; the order is paid once.
        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'success']);
        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'success']);

        $this->assertSame([42], $paid);
        $this->assertNull($payment->fresh()->subscription_id);
    }

    public function test_charge_requiring_3ds_asks_for_action(): void
    {
        $user = $this->customerWithCard();
        $this->gateway->requireActionNext();

        try {
            $user->charge(4950);
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $this->assertTrue($e->payment->decline_type === DeclineType::Authentication);
            $this->assertStringContainsString('/cashier/payments/', $e->payment->payUrl());
        }
    }

    public function test_the_pay_page_keeps_the_installments_of_a_charge_that_needs_3ds(): void
    {
        $user = $this->customerWithCard();
        $this->gateway->requireActionNext();

        try {
            $user->charge(90000, options: ['installments' => 3, 'metadata' => ['order_id' => 42]]);
            $this->fail('Expected an exception.');
        } catch (IncompletePayment $e) {
            $this->get($e->payment->payUrl())->assertRedirect();
        }

        $this->assertSame(3, $this->gateway->onSessionRequests[0]->installments);

        // A failed attempt on the pay page keeps them too.
        $retry = $user->payments()->where('off_session', false)->first();
        $this->assertSame(['order_id' => 42], $retry->metadata);
        $this->post(route('cashier.callback', ['fake', $retry->id]), ['status' => 'fail']);
        $this->get($retry->payUrl())->assertRedirect();

        $this->assertSame(3, $this->gateway->onSessionRequests[1]->installments);
    }

    public function test_single_payments_store_no_installments(): void
    {
        $payment = $this->customerWithCard()->charge(4950, options: ['metadata' => ['order_id' => 42]]);

        $this->assertSame(1, $payment->installments());
        $this->assertNull($payment->gateway_state);
    }

    public function test_driver_state_and_installments_are_kept_apart(): void
    {
        $payment = $this->createCustomer()->pay(90000, ['installments' => 3, 'success_url' => 'https://shop.test/thanks'])->payment();

        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'success']);

        $this->assertSame(3, $payment->fresh()->installments());
        $this->assertNull($this->gateway->completedContexts[0]->state(Payment::STATE_INSTALLMENTS));
    }

    public function test_charging_without_a_card_is_rejected(): void
    {
        $this->expectException(InvalidCustomer::class);

        $this->createCustomer()->charge(1000);
    }

    public function test_on_session_payment_completes_in_the_callback_and_saves_the_card(): void
    {
        $user = $this->createCustomer();

        $checkout = $user->pay(12900, [
            'description' => 'Annual report',
            'success_url' => 'https://shop.test/thanks',
            'cancel_url' => 'https://shop.test/cart',
            'save_card' => true,
        ]);

        $payment = $checkout->payment();
        $this->assertSame(PaymentStatus::RequiresAction, $payment->status);
        $this->assertSame('https://fake-gateway.test/pay/'.$payment->idempotency_key, $checkout->url());
        $this->assertStringEndsWith('/cashier/callback/fake/'.$payment->id, $this->gateway->onSessionRequests[0]->returnUrl);

        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'success'])
            ->assertRedirect('https://shop.test/thanks?payment='.$payment->id.'&success=1');

        $payment->refresh();
        $this->assertTrue($payment->isSucceeded());
        $this->assertNotNull($payment->payment_method_id);
        $this->assertTrue($user->hasDefaultPaymentMethod());

        // A second (duplicate) callback does not change anything.
        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'fail'])->assertRedirect();
        $this->assertTrue($payment->fresh()->isSucceeded());
    }

    public function test_failed_or_tampered_callbacks(): void
    {
        $user = $this->createCustomer();

        $payment = $user->pay(5000, ['cancel_url' => 'https://shop.test/cart'])->payment();

        $this->post(route('cashier.callback', ['fake', $payment->id]), ['signature' => 'invalid'])
            ->assertRedirect('https://shop.test/cart?payment='.$payment->id.'&success=0');

        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
        $this->assertSame('invalid_signature', $payment->fresh()->failure_code);
    }

    public function test_setup_payment_method_refunds_the_verification_charge(): void
    {
        $user = $this->createCustomer();

        $payment = $user->setupPaymentMethod(['success_url' => 'https://shop.test/cards'])->payment();

        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'success']);

        $this->assertTrue($user->hasDefaultPaymentMethod());
        $this->assertSame(100, $payment->fresh()->refunded_amount);
        $this->gateway->assertRefunded(100);
    }

    public function test_partial_and_full_refunds(): void
    {
        Event::fake([PaymentRefunded::class]);
        $user = $this->customerWithCard();
        $payment = $user->charge(10000);

        $refund = $payment->refund(2500, 'requested_by_customer');
        $this->assertTrue($refund->isSucceeded());
        $this->assertSame(2500, $payment->fresh()->refunded_amount);

        $user->refund($payment->fresh());
        $this->assertSame(10000, $payment->fresh()->refunded_amount);
        $this->gateway->assertRefunded(7500);

        Event::assertDispatchedTimes(PaymentRefunded::class, 2);

        $this->expectException(\InvalidArgumentException::class);
        $payment->fresh()->refund(1);
    }

    public function test_webhooks_confirm_processing_payments_and_reject_bad_signatures(): void
    {
        $user = $this->customerWithCard();
        $this->gateway->timeoutNext(actuallyCharged: true);

        try {
            $user->charge(3000);
        } catch (IncompletePayment $e) {
            $payment = $e->payment;
        }

        $this->assertSame(PaymentStatus::Processing, $payment->status);

        $this->postJson(route('cashier.webhook', 'fake'), ['type' => 'payment_succeeded', 'idempotency_key' => $payment->idempotency_key])
            ->assertForbidden();

        $this->postJson(route('cashier.webhook', 'fake'), ['type' => 'payment_succeeded', 'idempotency_key' => $payment->idempotency_key, 'amount' => 3000], ['X-Fake-Signature' => 'valid'])
            ->assertOk();

        $this->assertTrue($payment->fresh()->isSucceeded());
        $this->assertSame(1, Payment::count());
    }
}
