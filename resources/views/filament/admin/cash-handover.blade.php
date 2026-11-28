@php
    $h = $this->handover();
    $rows = $this->rows();
    $fmt = fn ($v) => $v === null ? '—' : number_format((float) $v, 2);
    $shifts = \App\Filament\Admin\Resources\CashSessions\CashSessionResource::class;
    $short = (float) $h->shortfall();
@endphp
<x-filament-panels::page>
    @include('filament.admin.partials.shift-chain-table', ['rows' => $rows, 'open' => null, 'fmt' => $fmt, 'shifts' => $shifts])

    <x-filament::section :heading="__('Cash receipt')">
        <table class="cs-table">
            @if ($h->voided_at)<tr class="cs-strong"><td colspan="2" style="color: rgb(220 38 38)">{{ __('Voided') }} — {{ $h->voided_at->format('Y-m-d H:i') }}</td></tr>@endif
            <tr><td>{{ __('Location') }}</td><td>{{ $h->location->name }}</td></tr>
            <tr><td>{{ __('Received by') }}</td><td>{{ $h->receiver?->name ?? '—' }} — {{ $h->received_at->format('Y-m-d H:i') }}</td></tr>
            @if ($h->fromSession)<tr><td>{{ __('Taken during the open shift of') }}</td><td><a class="text-primary-600 hover:underline" href="{{ $shifts::getUrl('view', ['record' => $h->fromSession]) }}">{{ $h->fromSession->user->name ?? '—' }}</a></td></tr>@endif
            <tr><td>{{ __('In the drawer') }}</td><td class="num">{{ $fmt($h->drawer_cash) }}</td></tr>
            <tr class="cs-strong"><td>{{ __('Amount received') }}</td><td class="num">{{ $fmt($h->amount) }}@if ($h->toAccount) → {{ $h->toAccount->name }}@endif @if ($h->transfer) ({{ $h->transfer->number }})@endif</td></tr>
            <tr><td>{{ __('Float left in the drawer') }}</td><td class="num">{{ $fmt($h->kept_float) }}</td></tr>
            @if ($short != 0)<tr class="cs-strong"><td>{{ __('Not accounted for at receipt') }}</td><td class="num" style="color: rgb(220 38 38)">{{ $fmt($short) }}</td></tr>@endif
            <tr><td>{{ __('Total shortage') }}</td><td class="num" style="color: rgb(220 38 38)">{{ $fmt(collect($rows)->filter(fn ($r) => $r['difference'] < 0)->sum('difference')) }}</td></tr>
            <tr><td>{{ __('Total overage') }}</td><td class="num">{{ $fmt(collect($rows)->filter(fn ($r) => $r['difference'] > 0)->sum('difference')) }}</td></tr>
            @if ($h->note)<tr><td>{{ __('Note') }}</td><td>{{ $h->note }}</td></tr>@endif
        </table>
    </x-filament::section>
</x-filament-panels::page>
