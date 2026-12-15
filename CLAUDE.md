# cashier-core

A gateway-agnostic subscription billing engine for Laravel (`CashierCore\`) with a Laravel Cashier (Stripe)-style API. Gateways are drivers in separate packages: `../cashier-iyzico`, `../cashier-sipay`, `../cashier-garanti`, `../cashier-paytr`, `../cashier-qnbpay`.

## Architecture
- **Contract:** `src/Contracts/Gateway.php`. A gateway only stores cards, charges them (off-session with a token, or on-session through 3DS / a hosted page), refunds, and looks payments up. Declines and timeouts come back as `ChargeResult`, never as exceptions.
- **Engine:** `src/Billing/*`:
  - `PaymentProcessor`: a write-ahead ledger. A `cashier_payments` row is committed before every gateway call.
  - `PaymentFinalizer`: idempotent; applies an outcome to the payment, its invoice and its subscription.
  - `InvoiceBuilder`: totals, the balance, gapless numbering.
  - `BillingRunner` (`cashier:bill`): advance → collect → reconcile → housekeeping.
  - `RefundSettler`: applies refund outcomes. A refund the gateway settles later stays `pending`, counts against `refundableAmount()`, and is settled by the refund webhook or by `findRefund()` (`ReconcilesRefunds`) in the billing run.
  - `Reconciler`, `DunningPolicy`, `PeriodCalculator` (anchor + k × interval, no month-end drift), `ProrationCalculator`, `LineItemAllocator` (positive basket lines that add up exactly).
- **Data:** prices come from `config/cashier-prices.php` (`PriceRepository`). A `unit_amount` snapshot is kept on each subscription item. Amounts are integers in minor units (`Gateway\Data\Money`).

## Safety rules (do not break)
- **Never resend a charge whose outcome is unknown.** A payment in `processing` must be reconciled with `findPayment(idempotencyKey)` first. iyzico does NOT reject a reused `conversationId`; it charges twice.
- **Each attempt gets a new idempotency key.** The unique `period_key` on invoices prevents double invoicing.
- **No lock across an HTTP call.** Lock order is subscription row, then invoice row.
- **Store user-provided dates through `Cashier::normalizeDate()`.** Eloquent stores the wall-clock time of the Carbon instance without converting its timezone.
- **Cashier routes are not in the `web` group** (gateway callbacks are cross-site POSTs). Model-bound routes need the `SubstituteBindings` middleware explicitly.

## Development
- Tests: `php vendor/bin/phpunit`. `Cashier::fake()` returns `Testing\FakeGateway`, which asserts positive basket items, exact sums, and no reused idempotency key. Use `TestCase::billAt('Y-m-d H:i')` to time-travel the billing run.
