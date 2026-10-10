<?php

namespace CashierCore;

use CashierCore\Contracts\Gateway;
use CashierCore\Contracts\PriceRepository;
use CashierCore\Gateway\GatewayManager;
use CashierCore\Models\Subscription;
use CashierCore\Models\SubscriptionItem;
use CashierCore\Prices\ConfigPriceRepository;
use CashierCore\Prices\Price;
use CashierCore\Testing\FakeGateway;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Formatter\IntlMoneyFormatter;
use Money\Money as MoneyPhp;
use NumberFormatter;

class Cashier
{
    const VERSION = '0.1.0';

    public static bool $registersRoutes = true;

    public static bool $deactivatePastDue = true;

    public static bool $deactivateIncomplete = true;

    public static string $subscriptionModel = Subscription::class;

    public static string $subscriptionItemModel = SubscriptionItem::class;

    /** @var callable|null */
    protected static $formatCurrencyUsing;

    /**
     * Get a gateway driver (the default one when no name is given).
     */
    public static function gateway(?string $name = null): Gateway
    {
        return app(GatewayManager::class)->driver($name);
    }

    /**
     * Register a gateway driver.
     */
    public static function extend(string $name, Closure $factory): void
    {
        app(GatewayManager::class)->extend($name, $factory);
    }

    /**
     * Use an in-memory fake gateway as the default gateway.
     */
    public static function fake(): FakeGateway
    {
        $fake = new FakeGateway;

        app(GatewayManager::class)->forgetDrivers();
        static::extend('fake', fn () => $fake);
        config(['cashier.gateway' => 'fake']);

        return $fake;
    }

    /**
     * Register prices at runtime, in addition to config/cashier-prices.php.
     */
    public static function prices(array $prices): void
    {
        $repository = app(PriceRepository::class);

        if (! $repository instanceof ConfigPriceRepository) {
            throw new InvalidArgumentException('Cashier::prices() requires the config price repository.');
        }

        $repository->register($prices);
    }

    public static function findPrice(string $id): Price
    {
        return app(PriceRepository::class)->find($id)
            ?? throw new InvalidArgumentException("Price [{$id}] is not defined in config/cashier-prices.php.");
    }

    /**
     * A new, unique idempotency key for a gateway call.
     */
    public static function newIdempotencyKey(string $prefix = 'ck'): string
    {
        return $prefix.'_'.Str::lower((string) Str::ulid());
    }

    public static function timezone(): string
    {
        return config('cashier.timezone', 'Europe/Istanbul');
    }

    /**
     * Convert a date to the application timezone before storing it (Eloquent stores the
     * wall-clock time of the Carbon instance without converting it).
     */
    public static function normalizeDate(\DateTimeInterface $date): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::instance($date)->setTimezone(config('app.timezone', 'UTC'));
    }

    public static function formatCurrencyUsing(callable $callback): void
    {
        static::$formatCurrencyUsing = $callback;
    }

    /**
     * Format an amount in minor units for display.
     */
    public static function formatAmount(int $amount, ?string $currency = null, ?string $locale = null, array $options = []): string
    {
        if (static::$formatCurrencyUsing) {
            return call_user_func(static::$formatCurrencyUsing, $amount, $currency, $locale, $options);
        }

        $money = new MoneyPhp($amount, new Currency(strtoupper($currency ?? config('cashier.currency'))));

        $numberFormatter = new NumberFormatter($locale ?? config('cashier.currency_locale'), NumberFormatter::CURRENCY);

        if (isset($options['min_fraction_digits'])) {
            $numberFormatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $options['min_fraction_digits']);
        }

        return (new IntlMoneyFormatter($numberFormatter, new ISOCurrencies))->format($money);
    }

    public static function ignoreRoutes(): static
    {
        static::$registersRoutes = false;

        return new static;
    }

    public static function keepPastDueSubscriptionsActive(): static
    {
        static::$deactivatePastDue = false;

        return new static;
    }

    public static function keepIncompleteSubscriptionsActive(): static
    {
        static::$deactivateIncomplete = false;

        return new static;
    }

    public static function useSubscriptionModel(string $model): void
    {
        static::$subscriptionModel = $model;
    }

    public static function useSubscriptionItemModel(string $model): void
    {
        static::$subscriptionItemModel = $model;
    }
}
