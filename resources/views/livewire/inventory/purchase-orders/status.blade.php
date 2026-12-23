{{-- An order's state as words, never colour alone. Expects $order (PurchaseOrder). --}}
@php
    use App\Models\Inventory\PurchaseOrder;

    $statusClass = match ($order->status) {
        PurchaseOrder::WAITING => 'bg-warning-fill text-warning',
        PurchaseOrder::REFUSED, PurchaseOrder::CANCELLED => 'bg-error-fill text-error',
        PurchaseOrder::RECEIVED => 'bg-success-fill text-success',
        PurchaseOrder::PASSED, PurchaseOrder::SENT, PurchaseOrder::PART_RECEIVED => 'bg-surface-tint text-copper-text',
        default => 'bg-surface-sunk text-ink-soft',
    };
@endphp
<span @class(['t-overline px-2 py-0.5 whitespace-nowrap', $statusClass]) data-status="{{ $order->status }}">{{ $order->statusLabel() }}</span>
