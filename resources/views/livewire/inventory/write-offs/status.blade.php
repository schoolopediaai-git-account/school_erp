{{-- A write-off's state as a word, never colour alone. Expects $row (StockEntry). --}}
@php
    [$statusText, $statusClass] = match (true) {
        $row->isReversed() => [__('Corrected'), 'bg-error-fill text-error'],
        $row->status === \App\Models\Inventory\StockEntry::PENDING => [__('Waiting to be passed'), 'bg-warning-fill text-warning'],
        $row->status === \App\Models\Inventory\StockEntry::REJECTED => [__('Refused'), 'bg-error-fill text-error'],
        default => [__('Done'), 'bg-success-fill text-success'],
    };
@endphp
<span @class(['t-overline px-2 py-0.5 whitespace-nowrap', $statusClass])>{{ $statusText }}</span>
