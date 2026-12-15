<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Gateway
    |--------------------------------------------------------------------------
    |
    | The gateway used for new customers and cards. Drivers register themselves
    | (e.g. "iyzico", "sipay"); "fake" is available for tests. Existing cards
    | and subscriptions always keep using the gateway they were created with.
    |
    */

    'gateway' => env('CASHIER_GATEWAY'),

    /*
    |--------------------------------------------------------------------------
    | Currency, Locale & Timezone
    |--------------------------------------------------------------------------
    |
    | Amounts are always integers in the currency's minor unit. Billing periods
    | are computed in the configured timezone so monthly renewals stay on the
    | same local day.
    |
    */

    'currency' => env('CASHIER_CURRENCY', 'TRY'),

    'currency_locale' => env('CASHIER_CURRENCY_LOCALE', 'tr'),

    'timezone' => env('CASHIER_TIMEZONE', 'Europe/Istanbul'),

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    */

    'path' => env('CASHIER_PATH', 'cashier'),

    /*
    |--------------------------------------------------------------------------
    | Incomplete Subscriptions
    |--------------------------------------------------------------------------
    |
    | Subscriptions whose first payment needs the customer (3DS / hosted page)
    | stay "incomplete" this long before they expire.
    |
    */

    'incomplete_expires_after_hours' => 23,

    /*
    |--------------------------------------------------------------------------
    | Trials
    |--------------------------------------------------------------------------
    |
    | What happens when a trial ends and the subscription has no card to
    | charge: "cancel", "pause" or "past_due".
    |
    */

    'trial_end_without_payment_method' => 'cancel',

    /*
    |--------------------------------------------------------------------------
    | Dunning
    |--------------------------------------------------------------------------
    |
    | Automatic retries of failed renewal payments, in days after the first
    | failure. After the last retry the final action is applied: "cancel",
    | "unpaid" or "pause". Hard declines (stolen, expired card...) are not
    | retried until the payment method changes.
    |
    */

    'dunning' => [
        'retry_days' => [1, 3, 5],
        'final_action' => 'cancel',
        'retry_on_payment_method_update' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Reconciliation
    |--------------------------------------------------------------------------
    |
    | Charges whose outcome is unknown (timeouts, 5xx) are looked up at the
    | gateway after "reconcile_after_minutes". If the gateway still has no
    | record after "reconcile_not_found_after_minutes", the attempt is marked
    | failed and retried with a new idempotency key.
    |
    */

    'reconcile_after_minutes' => 2,

    'reconcile_not_found_after_minutes' => 15,

    /*
    | A customer can pay on the bank's page without the result reaching us (the
    | browser was closed, the server was down). Payments still waiting for the
    | customer are therefore looked up too: first after 10 minutes, then at
    | doubling intervals, for this many hours. 0 turns it off.
    */

    'reconcile_unfinished_for_hours' => 24,

    /*
    |--------------------------------------------------------------------------
    | Invoices
    |--------------------------------------------------------------------------
    */

    'invoices' => [
        'series' => env('CASHIER_INVOICE_SERIES', 'INV'),
        'renderer' => null,
        'paper' => 'A4',
    ],

    /*
    |--------------------------------------------------------------------------
    | Logger
    |--------------------------------------------------------------------------
    |
    | A log channel for every gateway API call (CashierCore\Events\GatewayCalled).
    | Drivers mask card data and secrets before dispatching the event.
    |
    */

    'logger' => env('CASHIER_LOGGER'),

];
