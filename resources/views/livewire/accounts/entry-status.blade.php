{{-- A voucher's status as a word, never colour alone. Expects $status. --}}
@php
    $statusLabels = [
        'posted' => [__('Posted'), 'text-ink-soft'],
        'pending' => [__('Waiting for approval'), 'bg-warning-fill text-warning'],
        'rejected' => [__('Rejected'), 'bg-error-fill text-error'],
        'cancelled' => [__('Cancelled'), 'bg-error-fill text-error'],
    ];
    [$statusText, $statusClass] = $statusLabels[$status] ?? [$status, 'text-ink-muted'];
@endphp
<span @class(['t-overline px-2 py-0.5 whitespace-nowrap', $statusClass])>{{ $statusText }}</span>
