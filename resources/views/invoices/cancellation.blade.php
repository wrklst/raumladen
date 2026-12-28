{{-- Money that arrived for an order that never came about and went straight back: no supply, no VAT. --}}
@php
    use App\Support\Money;
    $seller = $s['seller'];
    $buyer = $s['buyer'];
    $amount = Money::format($s['totals']['gross'], $s['currency'], $s['locale']);
@endphp
<!DOCTYPE html>
<html lang="{{ $s['locale'] }}">
<head>
    <meta charset="utf-8">
    <title>{{ $s['number'] }}</title>
    @include('invoices.style')
</head>
<body>
    @if($logo = \App\Settings\Appearance::logoDataUri())
        <div style="text-align: right; margin-bottom: 6mm;"><img src="{{ $logo }}" alt="{{ $seller['name'] }}" style="max-height: 18mm; max-width: 60mm;"></div>
    @endif
    <div style="position: relative;">
        <div class="sender">{{ $seller['name'] }} · {{ $seller['address1'] }} · {{ $seller['zip'] }} {{ $seller['city'] }}</div>
        <div class="addr">
            @if($buyer['company']){{ $buyer['company'] }}<br>@endif
            {{ $buyer['name'] }}<br>
            {{ $buyer['address1'] }}<br>
            @if($buyer['address2']){{ $buyer['address2'] }}<br>@endif
            {{ $buyer['zip'] }} {{ $buyer['city'] }}<br>
            @if($buyer['country'] !== $seller['country']){{ $buyer['country_name'] }}@endif
        </div>
        <table class="meta">
            <tr><td>{{ __('Receipt no.') }}</td><td><strong>{{ $s['number'] }}</strong></td></tr>
            <tr><td>{{ __('Date') }}</td><td>{{ \Carbon\Carbon::parse($s['issued_at'])->translatedFormat('d.m.Y') }}</td></tr>
            <tr><td>{{ __('Order no.') }}</td><td>{{ $s['order']['number'] }}</td></tr>
            <tr><td>{{ __('Payment') }}</td><td>{{ $s['payment']['gateway_id'] }}</td></tr>
        </table>
    </div>

    <h1>{{ __('Cancellation receipt') }}</h1>

    <table class="totals">
        <tr class="total"><td>{{ __('Refunded amount') }}</td><td class="r">{{ $amount }}</td></tr>
    </table>

    <div class="note">
        <p>{{ __('Your payment of :amount for order :number arrived after the order had been cancelled. Nothing was delivered and no invoice was issued. The full amount is refunded via the original payment method; no VAT applies.', ['amount' => $amount, 'number' => $s['order']['number']]) }}</p>
    </div>

    <table class="footer">
        <tr>
            <td>{{ $seller['name'] }}<br>{{ $seller['address1'] }}<br>{{ $seller['zip'] }} {{ $seller['city'] }}<br>{{ $seller['email'] }}</td>
            <td>{{ $seller['register'] }}<br>@if($seller['representatives']){{ __('Represented by') }}: {{ $seller['representatives'] }}<br>@endif @if($seller['vat_id']){{ __('VAT ID') }}: {{ $seller['vat_id'] }}@endif</td>
            <td></td>
        </tr>
    </table>
</body>
</html>
