<?php

namespace CashierCore;

use CashierCore\Console\BillCommand;
use CashierCore\Console\DoctorCommand;
use CashierCore\Console\HealthCommand;
use CashierCore\Console\ReconcileCommand;
use CashierCore\Contracts\InvoiceIssuer;
use CashierCore\Contracts\InvoiceRenderer;
use CashierCore\Contracts\PriceRepository;
use CashierCore\Events\GatewayCalled;
use CashierCore\Events\InvoicePaid;
use CashierCore\Gateway\GatewayManager;
use CashierCore\Invoices\DompdfInvoiceRenderer;
use CashierCore\Listeners\LogGatewayCall;
use CashierCore\Prices\ConfigPriceRepository;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class CashierServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cashier.php', 'cashier');
        $this->mergeConfigFrom(__DIR__.'/../config/cashier-prices.php', 'cashier-prices');

        $this->app->singleton(GatewayManager::class, fn ($app) => new GatewayManager($app));
        $this->app->singleton(PriceRepository::class, ConfigPriceRepository::class);
        $this->app->bind(InvoiceRenderer::class, fn ($app) => $app->make(config('cashier.invoices.renderer') ?? DompdfInvoiceRenderer::class));
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'cashier');

        // Legal invoicing hook (e-Arşiv / e-Fatura), when the application binds one.
        Event::listen(InvoicePaid::class, function (InvoicePaid $event) {
            if ($this->app->bound(InvoiceIssuer::class) && $event->invoice->total > 0) {
                $this->app->make(InvoiceIssuer::class)->issue($event->invoice);
            }
        });

        // Every gateway API call, when CASHIER_LOGGER names a log channel.
        Event::listen(GatewayCalled::class, LogGatewayCall::class);

        if (Cashier::$registersRoutes) {
            Route::group([
                'prefix' => config('cashier.path'),
                'as' => 'cashier.',
            ], fn () => $this->loadRoutesFrom(__DIR__.'/../routes/web.php'));
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/cashier.php' => $this->app->configPath('cashier.php'),
                __DIR__.'/../config/cashier-prices.php' => $this->app->configPath('cashier-prices.php'),
            ], 'cashier-config');

            $this->publishesMigrations([
                __DIR__.'/../database/migrations' => $this->app->databasePath('migrations'),
            ], 'cashier-migrations');

            $this->publishes([
                __DIR__.'/../resources/views' => $this->app->resourcePath('views/vendor/cashier'),
            ], 'cashier-views');

            $this->commands([BillCommand::class, DoctorCommand::class, HealthCommand::class, ReconcileCommand::class]);
        }
    }
}
