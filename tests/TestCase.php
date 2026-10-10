<?php

namespace CashierCore\Tests;

use CashierCore\Billing\BillingRunner;
use CashierCore\Cashier;
use CashierCore\CashierServiceProvider;
use CashierCore\Gateway\Data\CardData;
use CashierCore\Testing\FakeGateway;
use CashierCore\Tests\Fixtures\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    use RefreshDatabase;

    protected FakeGateway $gateway;

    protected function getPackageProviders($app): array
    {
        return [CashierServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('app.url', 'https://shop.test');
        $app['config']->set('app.key', 'base64:2fl+Ktvkfl+Fuz4Qp/A75G2RTiWVA/ZoKZvp6fiiM10=');
        $app['config']->set('cashier.timezone', 'Europe/Istanbul');
        $app['config']->set('cashier-prices', [
            'basic-monthly' => ['product' => 'basic', 'name' => 'Basic', 'amount' => 10000, 'currency' => 'TRY', 'interval' => 'month'],
            'pro-monthly' => ['product' => 'pro', 'name' => 'Pro', 'amount' => 30000, 'currency' => 'TRY', 'interval' => 'month'],
            'seat-monthly' => ['product' => 'seats', 'name' => 'Seat', 'amount' => 5000, 'currency' => 'TRY', 'interval' => 'month'],
            'pro-yearly' => ['product' => 'pro', 'name' => 'Pro (yearly)', 'amount' => 300000, 'currency' => 'TRY', 'interval' => 'year'],
            'trial-monthly' => ['product' => 'basic', 'name' => 'Basic with trial', 'amount' => 10000, 'currency' => 'TRY', 'interval' => 'month', 'trial_days' => 14],
            'weekly' => ['product' => 'weekly', 'name' => 'Weekly', 'amount' => 2500, 'currency' => 'TRY', 'interval' => 'week'],
            'usd-monthly' => ['product' => 'usd', 'name' => 'USD', 'amount' => 1000, 'currency' => 'USD', 'interval' => 'month'],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-01-15 10:00:00');

        $this->gateway = Cashier::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function createCustomer(array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Ahmet Yılmaz',
            'email' => 'ahmet@example.com',
            'phone' => '+905350000000',
            'identity_number' => '74300864791',
            'address' => 'Altunizade Mah. No: 3',
            'city' => 'Istanbul',
            'country' => 'Turkey',
            'zip_code' => '34742',
        ], $attributes));
    }

    protected function card(string $number = '5528790000000008'): CardData
    {
        return new CardData($number, 'Ahmet Yilmaz', '12', '2030', '123');
    }

    protected function customerWithCard(array $attributes = []): User
    {
        $user = $this->createCustomer($attributes);
        $user->addPaymentMethod($this->card());

        return $user;
    }

    /**
     * Travel to a moment and run the billing run, like the scheduler would.
     */
    protected function billAt(string $moment): array
    {
        Carbon::setTestNow($moment);

        return app(BillingRunner::class)->run();
    }
}
