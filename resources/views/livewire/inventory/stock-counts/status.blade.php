{{-- A count's state as a word, never colour alone. Expects $row (StockCount). --}}
@php
    $statusClass = match ($row->status) {
        \App\Models\Inventory\StockCount::DRAFT => 'bg-surface-sunk text-ink-soft',
        \App\Models\Inventory\StockCount::SUBMITTED => 'bg-warning-fill text-warning',
        \App\Models\Inventory\StockCount::APPROVED => 'bg-success-fill text-success',
        default => 'bg-error-fill text-error',
    };
@endphp
<span @class(['t-overline px-2 py-0.5 whitespace-nowrap', $statusClass])>{{ $row->statusLabel() }}</span>
