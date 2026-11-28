@php
    $o = $this->overview();
    $fmt = fn ($v) => $v === null ? '—' : number_format((float) $v, 2);
    $shifts = \App\Filament\Admin\Resources\CashSessions\CashSessionResource::class;
@endphp
<x-filament-panels::page>
    @include('filament.admin.partials.shift-chain-table', ['rows' => $o['rows'], 'open' => $o['open'], 'fmt' => $fmt, 'shifts' => $shifts])

    <x-filament::section :heading="__('Totals')">
        <table class="cs-table">
            <tr><td>{{ __('Cash taken in these shifts') }}</td><td class="num">{{ $fmt($o['in']) }}</td></tr>
            <tr><td>{{ __('Cash paid out in these shifts') }}</td><td class="num">-{{ $fmt($o['out']) }}</td></tr>
            <tr><td>{{ __('Total shortage') }}</td><td class="num" style="color: rgb(220 38 38)">{{ $fmt($o['shortage']) }}</td></tr>
            <tr><td>{{ __('Total overage') }}</td><td class="num">{{ $fmt($o['overage']) }}</td></tr>
            @foreach ($o['by_cashier'] as $cashier => $short)
                <tr><td style="padding-inline-start: 1.5rem">{{ __('Shortage of :name', ['name' => $cashier]) }}</td><td class="num" style="color: rgb(220 38 38)">{{ $fmt($short) }}</td></tr>
            @endforeach
            <tr class="cs-strong"><td>{{ __('In the drawer now') }}</td><td class="num">{{ $fmt($o['drawer']) }}</td></tr>
        </table>
        <p style="opacity: .65; font-size: .85rem; margin-top: .5rem">{{ __('Each shift opens with what the one before it counted, so the drawer holds the last count, not the sum of the counts.') }}</p>
    </x-filament::section>
</x-filament-panels::page>
