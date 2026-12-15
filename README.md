# Cashier Core

A **gateway-agnostic payment and subscription billing engine for Laravel** with a [Laravel Cashier](https://laravel.com/docs/billing)-style API. It is built for payment gateways that have no usable subscription product, such as the Turkish gateways iyzico and Sipay.

Use it for subscriptions, for one-off payments in a regular online shop ([E-commerce](#e-commerce-one-off-orders)), or for both.

- **Gateway drivers** store cards and charge them: [`cashier-iyzico`](https://github.com/kenarsuleyman/cashier-iyzico), [`cashier-sipay`](https://github.com/kenarsuleyman/cashier-sipay), [`cashier-garanti`](https://github.com/kenarsuleyman/cashier-garanti) and [`cashier-qnbpay`](https://github.com/kenarsuleyman/cashier-qnbpay).
- **The engine** does everything else locally: subscriptions with trials, anchors, multiple prices and quantities; Stripe-style **proration**; grace-period cancel and resume; pause; **dunning** with retries; **invoices and receipts** (PDF); coupons; customer balance; webhooks.
- **Safe by design.** Every charge is written to a ledger *before* the gateway is called. A charge whose outcome is unknown (timeout, 5xx) is looked up, never re-sent. Each billing period can only be invoiced once.

Requires PHP 8.3+ and Laravel 12 or 13.

Version 0.x: the API may still change between minor versions.

## Installation

```bash
composer require kenarsuleyman/cashier-core kenarsuleyman/cashier-iyzico   # or cashier-sipay, cashier-garanti, cashier-qnbpay
php artisan vendor:publish --tag=cashier-migrations
php artisan vendor:publish --tag=cashier-config      # config/cashier.php and config/cashier-prices.php
php artisan migrate
```

```dotenv
CASHIER_GATEWAY=iyzico          # or sipay, garanti, qnbpay
CASHIER_CURRENCY=TRY
CASHIER_TIMEZONE=Europe/Istanbul
```

**Schedule the billing run.** Billing only happens when it runs. Shops without subscriptions need it too: it settles payments and refunds whose outcome was not known right away.

```php
// routes/console.php
Schedule::command('cashier:bill')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('cashier:health')->hourly();   // fails when billing stops working
```

### Billable model

```php
use CashierCore\Billable;

class User extends Authenticatable
{
    use Billable;
}
```

The gateway needs customer details. By default they are read from `first_name`/`last_name` (or `name`), `email`, `phone` (`+905…`), `identity_number` (TCKN), `address`, `city`, `country` and `zip_code`. Override any of `cashierFirstName()`, `cashierLastName()`, `cashierEmail()`, `cashierPhone()`, `cashierIdentityNumber()`, `cashierBillingAddress()` and `cashierShippingAddress()` to map your own columns.

### Prices

Gateways have no product catalog, so prices live in `config/cashier-prices.php`. Amounts are integers in **minor units** (kuruş):

```php
return [
    'pro-monthly' => ['product' => 'pro', 'name' => 'Pro', 'amount' => 19900, 'currency' => 'TRY', 'interval' => 'month', 'trial_days' => 14, 'tax_rate' => 20],
    'pro-yearly'  => ['product' => 'pro', 'name' => 'Pro (yearly)', 'amount' => 199000, 'currency' => 'TRY', 'interval' => 'year'],
    'seat'        => ['product' => 'seats', 'name' => 'Seat', 'amount' => 4900, 'currency' => 'TRY', 'interval' => 'month'],
];
```

- **Intervals:** `day`, `week` or `month` (with `interval_count`), or `year`.
- **Price snapshot:** the amount is copied to the subscription when it is created or swapped. Changing a price only affects new subscribers.
- **`tax_rate`:** an included KDV rate, shown on receipts.

## Payment methods

```php
// The PCI-light way: save the card with a first 3DS / hosted payment (see checkout below),
// or verify a card with a small charge that is refunded automatically:
return $user->setupPaymentMethod(['success_url' => route('billing')]);

// Directly with card data (puts you in PCI DSS scope, SAQ D):
$user->addPaymentMethod(new CardData($number, $holder, $month, $year, $cvc));

$user->paymentMethods;
$user->defaultPaymentMethod();
$user->updateDefaultPaymentMethod($method);
$user->deletePaymentMethod($method);
```

## Subscriptions

```php
// Charge the first period now with the default card.
$user->newSubscription('default', 'pro-monthly')->create();

// Multiple prices and quantities, a coupon, a fixed billing day.
$user->newSubscription('team', ['pro-monthly', 'seat' => 5])
    ->withCoupon('LAUNCH20')
    ->anchorBillingCycleOn(now()->startOfMonth()->addMonth())   // the first period is prorated
    ->create();

// Trial (from the price or explicit). Without a card the subscription is canceled at the end of the trial (configurable).
$user->newSubscription('default', 'pro-monthly')->trialDays(14)->create();

// The customer pays on a 3DS / hosted page; the card is saved for renewals.
return $user->newSubscription('default', 'pro-monthly')->checkout([
    'card' => $cardData,                 // omit to use the gateway's hosted page
    'success_url' => route('welcome'),
    'cancel_url' => route('pricing'),
]);
```

`create()` throws `CashierCore\Exceptions\IncompletePayment` when the first payment fails; the subscription stays `incomplete`. If `$e->requiresAction()`, redirect the customer to `$subscription->latestInvoice()->payUrl()` to complete 3DS.

### Checking status

```php
$user->subscribed();                       // valid: active, on trial or on grace period
$user->subscribed('default', 'pro-monthly');
$user->subscribedToProduct('pro');
$user->onTrial();
$user->hasIncompletePayment();

$subscription = $user->subscription();
$subscription->active(); $subscription->onTrial(); $subscription->pastDue(); $subscription->paused();
$subscription->onGracePeriod(); $subscription->canceled(); $subscription->ended();
$subscription->currentPeriodEnd();
```

Statuses are `incomplete`, `incomplete_expired`, `trialing`, `active`, `past_due`, `unpaid`, `paused` and `canceled`.

### Changing plans and quantities (proration)

```php
$subscription->swap('pro-yearly');               // prorations are added to the next invoice
$subscription->swapAndInvoice('pro-monthly');    // ...or charged immediately
$subscription->noProrate()->swap('basic-monthly');

$subscription->incrementQuantity(3, 'seat');
$subscription->incrementAndInvoice();
$subscription->updateQuantity(10, 'seat');
$subscription->addPrice('seat', 2);
$subscription->removePrice('seat');

$subscription->previewInvoice('pro-yearly');     // what the next invoice would look like
$subscription->upcomingInvoice();
```

Proration follows Stripe's rules:
- **Credits and charges:** unused time on the old items is credited, and remaining time on the new items is charged, rounded per line in kuruş.
- **Interval changes** (monthly → yearly) start a new cycle and are invoiced immediately.
- **Downgrades** that produce a net credit go to the customer balance and are used on the next invoices.

### Trials, cancel, pause

```php
$subscription->endTrial();                       // start billing now
$subscription->extendTrial(now()->addDays(7));

$subscription->cancel();                         // at period end; valid until then
$subscription->resume();                         // while on the grace period
$subscription->cancelAt($date);
$subscription->cancelNow();

$subscription->pause();                          // stop billing now
$subscription->pauseUntil(now()->addMonth());    // resume automatically
$subscription->unpause();                        // a new period starts if the old one ended
```

### Failed payments (dunning)

Renewals are charged without 3DS using the saved card. When a charge fails, the subscription becomes `past_due`, and what happens next depends on the decline type:

| Decline | What the engine does |
|---|---|
| **Soft** (e.g. insufficient funds) | Retried on days **1, 3 and 5** (`cashier.dunning.retry_days`) |
| **Hard** (stolen or expired card…) | Not retried until the customer changes the card (`$subscription->updatePaymentMethod($card)` retries at once) |
| **Authentication required** (3DS) | `PaymentActionRequired` is dispatched. Send the customer `$invoice->payUrl()`, a signed link (valid 7 days) to a page that runs 3DS with the saved card. |

After the retry window the final action applies: `cancel` (default), `unpaid` or `pause`. Listen to `SubscriptionPaymentFailed` / `PaymentActionRequired` to notify customers.

```php
$subscription->retryPayment();                   // pay the outstanding invoice now
```

## One-off charges

```php
$payment = $user->charge(4900, $paymentMethod, ['description' => 'Extra storage']);   // without 3DS
return $user->pay(4900, ['card' => $cardData, 'success_url' => ..., 'cancel_url' => ...]);  // 3DS
return $user->checkoutCharge(4900, 'Annual report');                                   // hosted page
$user->refund($payment, 1000);   // partial
$payment->refund();              // the rest
```

**`charge()` or `pay()`?**

| | `charge()` | `pay()` |
|---|---|---|
| Customer | Not involved: no page, no 3D Secure | Present: confirms on the bank's 3D Secure page or pays on the hosted page |
| Card | A stored card | A new card, a stored card, or none (hosted page) |
| Returns | The finished `Payment`, or throws | A `Checkout` to return from the controller; the result comes later |
| Typical use | Usage fees, pre-orders, one-click add-ons | A shop checkout |

Prefer `pay()` when the customer is there: with 3D Secure, liability for fraud chargebacks usually moves to the card's bank.

`charge()` throws `IncompletePayment` when the payment is declined, needs 3DS, or has an unknown outcome. In the unknown case the reconciler resolves the payment automatically.

**Lost callbacks.** When a customer pays on the bank's page but the result never reaches your app, the billing run finds the payment: it looks up unfinished payments after 10 minutes, then at doubling intervals for 24 hours (`cashier.reconcile_unfinished_for_hours`). `PaymentSucceeded` then fires as usual. A new card used for such a payment may not be saved.

**Pay links.** When `$e->requiresAction()` is true, send the customer to `$e->payment->payUrl()`, a signed link (valid 7 days) that runs 3D Secure. It is safe to open more than once: if an earlier attempt was paid, or its outcome is still unknown, the link shows that instead of starting another payment.

**Refunds that settle later.** Some gateways accept a refund and settle it later. Such a refund comes back with `isPending()`:
- it already counts against `$payment->refundableAmount()`, so the same money can't be refunded twice;
- `refunded_amount` and `PaymentRefunded` wait until the gateway confirms;
- the gateway's refund webhook settles it, or the billing run looks it up (drivers implementing `ReconcilesRefunds`);
- a rejected refund fires `RefundFailed` and frees the amount again.

**Payment options** can be a plain array or a fluent `PaymentOptions`. An unknown array key ("sucess_url") throws, suggesting the right name, instead of being ignored:

```php
use CashierCore\PaymentOptions;

return $user->pay(4900, PaymentOptions::make()
    ->card($cardData)
    ->saveCard()
    ->installments(3)
    ->successUrl(route('orders.thanks'))
    ->metadata(['order' => $order->id]));
```

`checkoutCharge()`, `setupPaymentMethod()` and `newSubscription(...)->checkout()` take the same options. `charge()` uses `description`, `items`, `category`, `installments`, `currency` and `metadata`; the rest only apply when the customer is present.

## E-commerce (one-off orders)

A shop needs no prices file and no subscriptions: add the `Billable` trait to your customer model and use `pay()`.

```php
use CashierCore\Gateway\Data\LineItem;
use CashierCore\Gateway\Data\Money;
use CashierCore\PaymentOptions;

// CheckoutController: 899.00 TRY of shoes + 50.00 TRY shipping
return $user->pay(94900, PaymentOptions::make()
    ->card($cardData)          // 3D Secure with your own card form; leave it out for the gateway's hosted page
    ->items([
        new LineItem('sku-1', 'Running shoes', Money::of(89900, 'TRY'), category: 'Shoes', physical: true),
        new LineItem('shipping', 'Shipping', Money::of(5000, 'TRY'), category: 'Shipping'),
    ])
    ->installments(3)
    ->metadata(['order_id' => $order->id])
    ->successUrl(route('orders.thanks', $order))
    ->cancelUrl(route('cart')));
```

**Mark the order as paid from the event**, not on the success page. The customer may close the browser before returning, and the `success=1` in the return URL can be typed by anyone:

```php
use CashierCore\Events\PaymentSucceeded;

Event::listen(function (PaymentSucceeded $event) {
    if ($orderId = $event->payment->metadata['order_id'] ?? null) {   // also fires for subscription payments
        Order::findOrFail($orderId)->markAsPaid($event->payment->id);
    }
});
```

- **Basket lines** must be positive and add up to the amount. The `LineItem` amount is the line total, not the unit price. Spread discounts over the lines.
- **A customer sent to `cancel_url` may still have paid.** If the gateway has not decided yet, the payment stays open and `PaymentSucceeded` can follow later. Check the payment's status before you release the stock.
- **Returning customers** can pay with a stored card: `->paymentMethod($method)` with 3D Secure, or `$user->charge($amount, $method, [...])` without it. Add `->saveCard()` to keep a new card.
- **Installments** (taksit): the amount is charged as given, so add any installment surcharge to the amount and the lines yourself. Drivers list the options for a card with `installmentOptions()`. If a `charge()` needs 3D Secure, the pay page it links to keeps the installments. They apply to card payments; on a hosted page it depends on the gateway.
- **Refunds:** `$user->refund($payment, 5000)` for a part, `$payment->refund()` for the rest.

### Guest checkout

Customers without an account pay through `Checkout::guest()`. It takes their details instead of a model, and the same options as `$user->pay()`:

```php
use CashierCore\Checkout;

return Checkout::guest([
    'name' => $request->name,              // or first_name and last_name
    'email' => $request->email,
    'phone' => $request->phone,            // +905…
    'identity_number' => $request->tckn,   // when your gateway needs it
    'address' => $request->address,
    'city' => $request->city,
    'zip_code' => $request->zip_code,
])->pay(94900, [
    'card' => $cardData,                   // leave it out for the gateway's hosted page
    'metadata' => ['order_id' => $order->id],
    'success_url' => route('orders.thanks', $order),
    'cancel_url' => route('cart'),
]);
```

- Name and e-mail are required. An optional `shipping_address` takes the same keys as `cashierShippingAddress()`.
- The payment has no `billable`: `$payment->isGuest()` is true and `$payment->customerProfile()` holds the details. Find it by the id you stored with the order: `Payment::find($id)->refund()`.
- Guests can't save cards or pay with a stored card, and they can't subscribe.

## Invoices, receipts, coupons, balance

```php
$user->invoices();
$invoice = $user->findInvoice('INV-2026-000042');
return $invoice->download(['vendor' => 'Your Company', 'vatNumber' => '1234567890']);   // PDF (composer require dompdf/dompdf)

$user->tab('Setup fee', 2500);       // added to the next invoice
$user->invoiceFor('Consulting', 50000);

Coupon::create(['code' => 'LAUNCH20', 'name' => 'Launch', 'percent_off' => 20, 'duration' => 'repeating', 'duration_in_cycles' => 3]);
$user->applyCoupon('WELCOME');                // customer-wide
$subscription->applyCoupon('LAUNCH20');

$user->creditBalance(5000, 'Goodwill');       // used on the next invoices
$user->balance();
```

- **Invoice numbers** are gapless per series and year (`INV-2026-000001`).
- **Receipts are not legal invoices.** To issue e-Arşiv / e-Fatura, bind `CashierCore\Contracts\InvoiceIssuer`; it is called for every paid invoice.

## Several merchant accounts of one gateway

A gateway name can carry a connection, `driver:connection`. The driver's factory receives the connection name and reads that connection's configuration (see each driver's README):

```php
$user->newSubscription('default', 'pro-monthly')->gateway('garanti:storeB')->create($method);
Cashier::gateway('iyzico:marketplace')->installmentOptions(Money::of(10000, 'TRY'), '552879');
```

Payments, payment methods and customers remember the full name, so renewals, refunds and reconciliation use the same account.

## Health check and logging

```bash
php artisan cashier:doctor                      # every registered gateway
php artisan cashier:doctor --gateway=garanti:storeB
```

`cashier:doctor` reports each driver's configuration problems and whether its API answers (drivers implement `CashierCore\Contracts\ChecksHealth`).

Set `CASHIER_LOGGER` to a log channel to log every gateway API call, with card data and secrets masked by the driver. Each call also dispatches `CashierCore\Events\GatewayCalled`, which you can listen to for metrics.

## Events

- **Subscriptions:** `SubscriptionCreated`, `SubscriptionUpdated`, `SubscriptionRenewed`, `SubscriptionPaymentFailed`, `SubscriptionCanceled`, `SubscriptionPaused`, `SubscriptionResumed`.
- **Payments:** `PaymentSucceeded`, `PaymentFailed`, `PaymentActionRequired`, `PaymentRefunded`, `RefundFailed`, `PaymentReconciliationStalled`, `RefundReconciliationStalled`.
- **Invoices:** `InvoiceFinalized`, `InvoicePaid`.
- **Gateway:** `ChargebackReceived`, `WebhookReceived`, `WebhookHandled`, `GatewayCalled`.

## Routes

These routes are registered under `/cashier`, outside the `web` group, because gateways POST to them cross-site:

| Route | Purpose |
|---|---|
| `POST\|GET /cashier/callback/{gateway}/{payment}` | Return URL after 3DS or a hosted page |
| `POST /cashier/webhook/{gateway}` | Gateway webhooks (optional; verified by the driver) |
| `GET /cashier/invoices/{invoice}/pay` | Signed pay page for an invoice |
| `GET /cashier/payments/{payment}` | Signed pay page for a payment |

## Testing your application

```php
use CashierCore\Cashier;

$gateway = Cashier::fake();                  // in-memory gateway
$gateway->declineNext('insufficient_funds');
$gateway->timeoutNext(actuallyCharged: true);
$gateway->refundsSettleLater();             // refunds answer pending; settle with settleRefund($key)

$user->newSubscription('default', 'pro-monthly')->create($user->addPaymentMethod($cardData));

$this->travelTo(now()->addMonth());
$this->artisan('cashier:bill');

$gateway->assertCharged(19900, times: 2);
```

`FakeGateway` also asserts the invariants the real gateways need:
- basket items are positive;
- items add up to the charged amount;
- no idempotency key is ever sent twice.

## Writing a driver

Implement `CashierCore\Contracts\Gateway` and register it:

```php
// $connection is null for "mygateway" and "storeB" for "mygateway:storeB".
Cashier::extend('mygateway', fn ($app, ?string $connection = null) => new MyGateway(...));
```

- **Keep driver data in `PendingAction::$state`, not in strings.** Whatever an on-session flow needs at completion (the flow used, a card stored before 3DS…) goes in the `state` array; the engine stores it with the payment and hands it back as `PendingPaymentContext::$state` (`$context->state('savedCard.token')`).
- **Optional interfaces:** `UpdatesCards`, `SupportsInstallments`, `ChecksHealth` (for `cashier:doctor`), `ReconcilesRefunds` (for gateways whose refunds settle later). Dispatch `GatewayCalled` from your HTTP client, with card data masked.

- **Report outcomes, don't throw.** Declines and timeouts are returned as `ChargeResult` (`failed` with a `DeclineType`, `requiresAction`, `unknown`), never thrown.
- **`findPayment()` must find a payment by the idempotency key.**
- **Refunds a gateway settles later** return `RefundResult::pending()`. Report the outcome from `parseWebhook()` as `WebhookType::Refunded` / `RefundFailed`, and implement `ReconcilesRefunds::findRefund()`. A lookup gets `RefundLookup::$settledAmount`, the refunds of the payment settled before this one, for gateways that only report a refunded total.
- **Run the shared invariants.** Use `CashierCore\Testing\FakeGateway` as the reference for the contract's semantics.

## License

MIT. See [LICENSE](LICENSE).
