@php
    $fmt = fn (int $amount) => \CashierCore\Cashier::formatAmount($amount, $invoice->currency);
    $customer = $invoice->customer_snapshot ?? [];
    $tz = \CashierCore\Cashier::timezone();
    $payment = $invoice->payments()->where('status', 'succeeded')->first();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Receipt') }} {{ $invoice->number }}</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 12px; color: #1d2330; margin: 0; }
        .wrap { padding: 32px; }
        table { width: 100%; border-collapse: collapse; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        .muted { color: #6b7385; }
        .right { text-align: right; }
        .items th { text-align: left; border-bottom: 2px solid #1d2330; padding: 6px 4px; font-size: 11px; text-transform: uppercase; }
        .items td { border-bottom: 1px solid #e3e6ec; padding: 7px 4px; vertical-align: top; }
        .totals td { padding: 4px; }
        .totals .grand td { border-top: 2px solid #1d2330; font-weight: bold; font-size: 14px; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 4px; background: #e3f6e8; color: #1e7a3c; font-weight: bold; }
    </style>
</head>
<body>
<div class="wrap">
    <table>
        <tr>
            <td>
                <h1>{{ $vendor ?? config('app.name') }}</h1>
                @isset($street)<div>{{ $street }}</div>@endisset
                @isset($location)<div>{{ $location }}</div>@endisset
                @isset($phone)<div>{{ $phone }}</div>@endisset
                @isset($email)<div>{{ $email }}</div>@endisset
                @isset($url)<div>{{ $url }}</div>@endisset
                @isset($vatNumber)<div>{{ __('Tax number') }}: {{ $vatNumber }}</div>@endisset
            </td>
            <td class="right">
                <h1>{{ __('Receipt') }}</h1>
                <div>{{ $invoice->number }}</div>
                <div class="muted">{{ $invoice->date()->setTimezone($tz)->format('d.m.Y') }}</div>
                @if ($invoice->isPaid())<div style="margin-top:6px"><span class="badge">{{ __('Paid') }}</span></div>@endif
            </td>
        </tr>
    </table>

    <p style="margin: 24px 0 16px">
        <strong>{{ $customer['name'] ?? '' }}</strong><br>
        @if (! empty($customer['email'])){{ $customer['email'] }}<br>@endif
        @if (! empty($customer['address']['address'])){{ $customer['address']['address'] }}, {{ $customer['address']['city'] ?? '' }} {{ $customer['address']['country'] ?? '' }}<br>@endif
        @if (! empty($customer['identity_number'])){{ __('ID number') }}: {{ $customer['identity_number'] }}@endif
    </p>

    <table class="items">
        <thead>
        <tr>
            <th>{{ __('Description') }}</th>
            <th>{{ __('Period') }}</th>
            <th class="right">{{ __('Amount') }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($invoice->lines as $line)
            <tr>
                <td>{{ $line->description }}</td>
                <td class="muted">
                    @if ($line->period_start && $line->period_end)
                        {{ $line->period_start->setTimezone($tz)->format('d.m.Y') }} – {{ $line->period_end->setTimezone($tz)->format('d.m.Y') }}
                    @endif
                </td>
                <td class="right">{{ $fmt($line->amount) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>

    <table class="totals" style="margin-top: 12px; width: 45%; margin-left: 55%">
        <tr><td>{{ __('Subtotal') }}</td><td class="right">{{ $fmt($invoice->subtotal) }}</td></tr>
        @if ($invoice->discount_total > 0)
            <tr><td>{{ __('Discount') }}</td><td class="right">-{{ $fmt($invoice->discount_total) }}</td></tr>
        @endif
        @if ($invoice->tax_total > 0)
            <tr><td class="muted">{{ __('Included tax (KDV)') }}</td><td class="right muted">{{ $fmt($invoice->tax_total) }}</td></tr>
        @endif
        @if ($invoice->starting_balance !== 0 && $invoice->amount_due !== $invoice->total)
            <tr><td>{{ __('Applied balance') }}</td><td class="right">{{ $fmt($invoice->amount_due - $invoice->total) }}</td></tr>
        @endif
        <tr class="grand"><td>{{ __('Total') }}</td><td class="right">{{ $fmt($invoice->total) }}</td></tr>
        <tr><td>{{ __('Amount paid') }}</td><td class="right">{{ $fmt($invoice->amount_paid) }}</td></tr>
    </table>

    @if ($payment)
        <p class="muted" style="margin-top: 24px">
            {{ __('Paid on :date', ['date' => $payment->paid_at?->setTimezone($tz)->format('d.m.Y H:i')]) }}
            @if ($payment->paymentMethod) · {{ $payment->paymentMethod->brand }} •••• {{ $payment->paymentMethod->last_four }}@endif
        </p>
    @endif

    <p class="muted" style="margin-top: 32px; font-size: 10px">{{ __('This document is a payment receipt, not an e-Arşiv / e-Fatura invoice.') }}</p>
</div>
</body>
</html>
