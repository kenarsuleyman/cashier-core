<?php

namespace CashierCore\Tests\Feature;

use CashierCore\Cashier;
use CashierCore\Events\GatewayCalled;
use CashierCore\Gateway\GatewayManager;
use CashierCore\PaymentOptions;
use CashierCore\Testing\FakeGateway;
use CashierCore\Tests\TestCase;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class DeveloperExperienceTest extends TestCase
{
    public function test_payment_options_can_be_built_fluently(): void
    {
        $user = $this->createCustomer();

        $checkout = $user->pay(5000, PaymentOptions::make()
            ->card($this->card('5528790000000008'))
            ->saveCard()
            ->successUrl('https://shop.test/thanks')
            ->description('Report')
            ->installments(3)
            ->metadata(['order' => 42]));

        $payment = $checkout->payment();
        $request = $this->gateway->onSessionRequests[0];

        $this->assertTrue($payment->save_card);
        $this->assertSame('https://shop.test/thanks', $payment->success_url);
        $this->assertSame('Report', $payment->description);
        $this->assertSame(3, $request->installments);
        $this->assertSame(['order' => 42], $payment->metadata);
        $this->assertSame('0008', $request->source->lastFour());
    }

    public function test_unknown_options_fail_loudly_with_a_suggestion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown payment option [sucess_url], did you mean [success_url]?');

        $this->createCustomer()->pay(5000, ['sucess_url' => 'https://shop.test/thanks']);
    }

    public function test_option_builders_are_immutable(): void
    {
        $base = PaymentOptions::make()->description('Base');
        $saving = $base->saveCard();

        $this->assertSame(['description' => 'Base'], $base->toArray());
        $this->assertSame(['description' => 'Base', 'save_card' => true], $saving->toArray());
    }

    public function test_gateway_state_is_stored_and_handed_back_on_completion(): void
    {
        $user = $this->createCustomer();
        $payment = $user->pay(5000, ['save_card' => true])->payment();

        $this->assertSame(['flow' => 'hosted', 'save' => true], $payment->fresh()->gateway_state);

        $this->post(route('cashier.callback', ['fake', $payment->id]), ['status' => 'success']);

        $context = $this->gateway->completedContexts[0];
        $this->assertSame('hosted', $context->state('flow'));
        $this->assertTrue($context->state('save'));
        $this->assertNull($context->state('missing'));
    }

    public function test_gateways_can_be_resolved_per_connection(): void
    {
        $made = [];

        Cashier::extend('multi', function ($app, ?string $connection) use (&$made) {
            $made[] = $connection;

            return new FakeGateway;
        });

        $default = Cashier::gateway('multi');
        $storeB = Cashier::gateway('multi:storeB');

        $this->assertNotSame($default, $storeB);
        $this->assertSame($storeB, Cashier::gateway('multi:storeB'));
        $this->assertSame([null, 'storeB'], $made);
        $this->assertSame(['multi', 'storeB'], GatewayManager::parse('multi:storeB'));
        $this->assertSame(['multi', null], GatewayManager::parse('multi'));
    }

    public function test_doctor_reports_each_gateway(): void
    {
        $this->artisan('cashier:doctor', ['--gateway' => ['fake']])
            ->expectsOutputToContain('fake gateway: always healthy')
            ->assertSuccessful();

        $this->artisan('cashier:doctor', ['--gateway' => ['missing']])
            ->expectsOutputToContain('configuration')
            ->assertFailed();
    }

    public function test_gateway_calls_are_logged_to_the_configured_channel(): void
    {
        config(['cashier.logger' => 'cashier-test']);
        Log::shouldReceive('channel')->once()->with('cashier-test')->andReturnSelf();
        Log::shouldReceive('warning')->once()->withArgs(fn ($message, $context) => $message === 'fake POST /pay'
            && $context['status'] === 503 && $context['request'] === ['amount' => '10.00']);

        GatewayCalled::dispatch('fake', 'POST', '/pay', ['amount' => '10.00'], 'Service Unavailable', 503, 12.5);
    }
}
