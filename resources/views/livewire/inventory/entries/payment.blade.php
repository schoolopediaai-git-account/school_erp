{{-- How a sale or a return was settled, in plain words; "—" for everything else. Expects $row (StockEntry, paymentMode loaded). --}}
@php
    use App\Models\Inventory\StockEntry;

    $mode = $row->paymentMode?->name;

    $paid = match ($row->payment) {
        StockEntry::PAY_NOW => $mode ? __('Paid · :mode', ['mode' => $mode]) : __('Paid'),
        StockEntry::PAY_FEE_DUES => __('Added to the fees'),
        StockEntry::PAY_FEES_PAID => __('Paid with the fees'),
        StockEntry::PAY_EXCHANGE => __('Size exchange'),
        StockEntry::PAY_REFUND => $mode ? __('Money back · :mode', ['mode' => $mode]) : __('Money back'),
        default => match (true) {
            $row->type === StockEntry::RECEIVE => $row->vendor_ledger_id ? __('Shop bill') : __('Cash bill'),
            default => '—',
        },
    };
@endphp
{{ $paid }}
