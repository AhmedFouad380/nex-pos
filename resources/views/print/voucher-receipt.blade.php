@php
    $in = $payment->direction->value === 'in';
    $fmt = fn ($v) => number_format((float) $v, $settings->currency_precision);
    $party = $payment->contact?->name ?? $payment->counterAccount?->name ?? '—';
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <title>{{ $payment->number }}</title>
    <style>
        @page { size: {{ $layout->width() }}mm auto; margin: 0; }
        * { box-sizing: border-box; }
        body { width: {{ $layout->width() }}mm; margin: 0; padding: 3mm; font-family: Tahoma, Arial, sans-serif; font-size: {{ $layout->width() < 70 ? '11px' : '12px' }}; color: #000; }
        .center { text-align: center; }
        .muted { font-size: 0.9em; }
        h1 { font-size: 1.35em; margin: 0 0 2px; }
        h2 { font-size: 1.25em; margin: 0; border: 2px solid #000; padding: 3px; text-align: center; }
        .logo { max-width: 60%; max-height: 22mm; }
        hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 2px 0; vertical-align: top; }
        .num { text-align: end; white-space: nowrap; }
        .total td { font-weight: bold; font-size: 1.3em; border-top: 1px solid #000; padding-top: 4px; }
        .void { border: 2px solid #000; padding: 4px; font-weight: bold; text-align: center; margin: 5px 0; }
        .barcode { height: 12mm; margin: 4px auto 0; width: 85%; }
        .pre { white-space: pre-line; }
    </style>
</head>
<body @if ($autoPrint) onload="window.print()" @endif>
    <div class="center">
        @if ($logo)<img src="{{ $logo }}" class="logo" alt=""><br>@endif
        @if ($layout->show('show_business_name'))<h1>{{ $settings->business_name }}</h1>@endif
        @if ($payment->location && $layout->show('show_location_name'))<div class="muted">{{ $payment->location->name }}@if ($payment->location->phone) — {{ $payment->location->phone }}@endif</div>@endif
        @if ($text = $layout->text('header_text'))<div class="muted pre">{{ $text }}</div>@endif
    </div>
    <hr>
    <h2>{{ $in ? __('Receipt voucher') : __('Payment voucher') }}</h2>
    <div style="margin-top: 4px">{{ __('Number') }}: <strong>{{ $payment->number }}</strong></div>
    <div>{{ __('Date') }}: {{ $payment->paid_at->format($settings->date_format.' H:i') }}</div>
    @if ($payment->creator)<div>{{ __('Cashier') }}: {{ $payment->creator->name }}</div>@endif
    @if ($payment->voided_at)<div class="void">{{ __('Voided') }}</div>@endif
    <hr>
    <table>
        <tr><td>{{ $in ? __('Received from') : __('Paid to') }}</td><td class="num"><strong>{{ $party }}</strong></td></tr>
        <tr><td>{{ __('Payment method') }}</td><td class="num">{{ $payment->paymentMethod->name }}</td></tr>
        <tr class="total"><td>{{ __('Amount') }}</td><td class="num">{{ $fmt($payment->amount) }} {{ $symbol }}</td></tr>
    </table>
    <div class="muted" style="margin-top: 4px">{{ $words }}</div>
    @if ($payment->note)<hr><div><strong>{{ __('Note') }}:</strong> <span class="pre">{{ $payment->note }}</span></div>@endif
    @if ($layout->show('show_barcode'))<div class="barcode">{!! \App\Domain\Printing\Services\Code128::svg($payment->number) !!}</div>@endif
    @if ($text = $layout->text('footer_text'))<hr><div class="center muted pre">{{ $text }}</div>@endif
</body>
</html>
