{{-- A stock entry's state as a word, never colour alone. Expects $row (StockEntry). --}}
@php
    [$statusText, $statusClass] = match (true) {
        $row->isReversal() => [__('Correction'), 'bg-warning-fill text-warning'],
        $row->isReversed() => [__('Corrected'), 'bg-error-fill text-error'],
        $row->status === \App\Models\Inventory\StockEntry::PENDING => [__('Waiting to be passed'), 'bg-warning-fill text-warning'],
        $row->status === \App\Models\Inventory\StockEntry::REJECTED => [__('Refused'), 'bg-error-fill text-error'],
        default => [__('Done'), 'text-ink-soft'],
    };
@endphp
<span @class(['t-overline px-2 py-0.5 whitespace-nowrap', $statusClass])>{{ $statusText }}</span>
