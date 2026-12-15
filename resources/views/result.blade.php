<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ config('app.name') }}</title>
    <style>
        body { font: 16px/1.5 system-ui, sans-serif; display: grid; place-items: center; min-height: 100vh; margin: 0; padding: 16px; background: #f5f6f8; color: #1d2330; }
        .card { background: #fff; border: 1px solid #dfe3ea; border-radius: 10px; padding: 24px 28px; max-width: 420px; }
        .ok { color: #1e7a3c; } .fail { color: #b3261e; }
    </style>
</head>
<body>
    <div class="card">
        @if (isset($payment) && $payment?->isSucceeded())
            <h1 class="ok">{{ __('Payment successful') }}</h1>
            <p>{{ $payment->amount() }}</p>
        @elseif (isset($invoice) && $invoice->isPaid())
            <h1 class="ok">{{ __('Invoice paid') }}</h1>
            <p>{{ $invoice->number }} · {{ $invoice->total() }}</p>
        @elseif ($checking ?? false)
            <h1>{{ __('Payment is being checked') }}</h1>
            <p>{{ __('We are confirming this payment with the bank. Please do not pay again; open this page again in a few minutes.') }}</p>
        @else
            <h1 class="fail">{{ __('Payment not completed') }}</h1>
            @if ($payment?->failure_message)
                <p>{{ $payment->failure_message }}</p>
            @endif
        @endif
    </div>
</body>
</html>
