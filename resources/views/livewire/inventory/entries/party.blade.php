{{-- Who the entry was with, in plain words. Expects $row (StockEntry, with reverses, student, staff, department and vendor loaded). --}}
@php
    use App\Models\Inventory\StockEntry;

    $student = $row->student?->fullName();

    $party = match ($row->type) {
        StockEntry::RECEIVE => $row->vendor?->name ?? __('No shop (cash)'),
        StockEntry::ISSUE => $row->staff?->fullName() ?? $row->department?->name ?? '—',
        StockEntry::TRANSFER => __(':from to :to', ['from' => $row->store?->name, 'to' => $row->toStore?->name]),
        StockEntry::OPENING => __('Already in the store'),
        StockEntry::SALE => $student ?? '—',
        StockEntry::RETURN => match ($row->return_from) {
            StockEntry::FROM_VENDOR => __('Back to :vendor', ['vendor' => $row->vendor?->name ?? __('the shop')]),
            StockEntry::FROM_STUDENT => __('From :name', ['name' => $student ?? __('a student')]),
            StockEntry::FROM_STAFF => __('From :name', ['name' => $row->staff?->fullName() ?? __('a member of staff')]),
            StockEntry::FROM_DEPARTMENT => __('From :name', ['name' => $row->department?->name ?? __('a department')]),
            default => '—',
        },
        StockEntry::WRITEOFF => __('Out of stock as damaged or lost'),
        StockEntry::ADJUSTMENT => __('Stock count'),
        StockEntry::REVERSAL => __('Corrects :number', ['number' => $row->reverses?->number ?? '—']),
        default => '—',
    };
@endphp
{{ $party }}
