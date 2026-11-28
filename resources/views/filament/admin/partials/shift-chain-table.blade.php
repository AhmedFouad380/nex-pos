{{-- The shifts of a branch drawer in order, each opening with what the one before it counted. --}}
<style>
    .cs-table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
    .cs-table td, .cs-table th { padding: 0.45rem 0.3rem; border-bottom: 1px solid rgb(127 127 127 / 0.2); text-align: start; }
    .cs-table .num { text-align: end; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .cs-strong td { font-weight: 700; }
</style>
<x-filament::section :heading="__('Shifts')">
    <div style="overflow-x: auto">
        <table class="cs-table">
            <tr><th>{{ __('Cashier') }}</th><th>{{ __('Opened at') }}</th><th>{{ __('Closed at') }}</th><th class="num">{{ __('Opening cash') }}</th>
                <th class="num">{{ __('Cash in') }}</th><th class="num">{{ __('Cash out') }}</th><th class="num">{{ __('Expected in drawer') }}</th>
                <th class="num">{{ __('Counted cash') }}</th><th class="num">{{ __('Difference') }}</th></tr>
            @forelse ([...$rows, ...($open ? [$open] : [])] as $r)
                <tr>
                    <td><a href="{{ $shifts::getUrl('view', ['record' => $r['session']]) }}" class="text-primary-600 hover:underline">{{ $r['cashier'] }}</a>
                        @if ($r['found'] !== null)<div style="font-size: .8rem; color: rgb(217 119 6)">{{ __('Found on opening') }}: {{ $fmt($r['found']) }}</div>@endif</td>
                    <td style="white-space: nowrap">{{ $r['session']->opened_at->format('Y-m-d H:i') }}</td>
                    <td style="white-space: nowrap">{{ $r['session']->closed_at?->format('Y-m-d H:i') ?? __('Still open') }}</td>
                    <td class="num">{{ $fmt($r['opening']) }}</td>
                    <td class="num">{{ $fmt($r['in']) }}</td>
                    <td class="num">-{{ $fmt($r['out']) }}</td>
                    <td class="num">{{ $fmt($r['expected']) }}</td>
                    <td class="num">{{ $fmt($r['counted']) }}</td>
                    <td class="num" @if (($r['difference'] ?? 0) < 0) style="color: rgb(220 38 38); font-weight: 700" @endif>{{ $fmt($r['difference']) }}</td>
                </tr>
            @empty
                <tr><td colspan="9" style="text-align: center; opacity: .65; padding: 1rem">{{ __('No shifts are waiting for their receipt.') }}</td></tr>
            @endforelse
        </table>
    </div>
</x-filament::section>
