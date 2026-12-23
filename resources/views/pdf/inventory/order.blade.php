{{--
    An order to a shop (M19-09): school, order number and date, the shop,
    where to deliver and by when, the lines (item, size, how many, rate,
    amount), the total, notes and a line to sign. A4; same print styling as
    the store's slips and receipts. Data from PurchaseOrderPdfController::data().
    Easy English (inventory-module.md §2.1) - "Order", "Shop".
--}}
@php
    use App\Support\Fees\Money;

    $sizes = collect($lines)->contains(fn ($l) => $l['size'] !== '');
    $notes = collect($lines)->contains(fn ($l) => ($l['notes'] ?? '') !== '');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Order :no', ['no' => $order->number]) }}</title>
    <style>
        @page { margin: 14mm 14mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 10px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        .school { text-align: center; }
        .school .name { font-size: 15px; font-weight: bold; letter-spacing: .02em; }
        .school .line { font-size: 8px; color: #5f6770; margin-top: 1px; }

        .band { margin-top: 8px; padding: 4px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 11px; font-weight: bold; text-transform: uppercase; letter-spacing: .10em; }

        .parties { margin-top: 10px; }
        .parties td { width: 50%; vertical-align: top; padding: 0 8px 0 0; }
        .k { font-size: 7.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }
        .shop { font-size: 11px; font-weight: bold; margin-top: 2px; }
        .small { font-size: 8.5px; color: #3d434a; margin-top: 1px; }

        .meta { margin-top: 10px; }
        .meta td { padding: 2px 0; vertical-align: top; }
        .meta .k { width: 18%; }
        .meta .v { width: 32%; font-weight: bold; }

        .grid { margin-top: 10px; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 5px 6px; }
        .grid th { background: #f1ede8; font-size: 7.5px; text-transform: uppercase; letter-spacing: .04em; text-align: left; }
        .grid .n { text-align: right; }
        .grid .total td { font-weight: bold; background: #f1ede8; }

        .narr { margin-top: 8px; }

        .stamp { margin-top: 10px; padding: 5px 6px; border: 1px solid #b3261e; color: #b3261e; font-weight: bold; text-align: center; letter-spacing: .08em; text-transform: uppercase; }

        .sign { margin-top: 18mm; }
        .sign td { width: 50%; padding: 0 10px; font-size: 8px; color: #5f6770; text-align: center; vertical-align: top; }
        .sign .rule { border-top: 1px solid #1f2328; padding-top: 3px; }

        .foot { margin-top: 8px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
    {{-- The school's print header image (Settings → School details) when it has one, else the header made from the details. --}}
    @if (! empty($letterheadImage))
        @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => 182, 'max' => 30, 'alt' => $school?->name])
    @else
        <div class="school">
            <div class="name">{{ $school?->name }}</div>
            @foreach ($letterhead as $line)
                <div class="line">{{ $line }}</div>
            @endforeach
        </div>
    @endif

    <div class="band">{{ __('Order') }}</div>

    @if ($stamp)
        <div class="stamp">{{ $stamp }}</div>
    @endif

    <table class="parties">
        <tr>
            <td>
                <div class="k">{{ __('To (shop)') }}</div>
                <div class="shop">{{ $shop }}</div>
                @foreach ($shopLines as $line)
                    <div class="small">{{ $line }}</div>
                @endforeach
            </td>
            <td>
                <div class="k">{{ __('Deliver to') }}</div>
                <div class="shop">{{ $school?->name }}</div>
                <div class="small">{{ $store }}</div>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr>
            <td class="k">{{ __('Order no.') }}</td>
            <td class="v">{{ $order->number }}</td>
            <td class="k">{{ __('Date') }}</td>
            <td class="v">{{ $order->order_date->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <td class="k">{{ __('Please send by') }}</td>
            <td class="v">{{ $order->expected_on?->format('d/m/Y') ?? '—' }}</td>
            <td class="k">{{ __('Items') }}</td>
            <td class="v">{{ count($lines) }}</td>
        </tr>
    </table>

    <table class="grid">
        <thead>
            <tr>
                <th style="width:5%">#</th>
                <th>{{ __('Item') }}</th>
                @if ($sizes)
                    <th style="width:10%">{{ __('Size') }}</th>
                @endif
                <th class="n" style="width:10%">{{ __('Qty') }}</th>
                <th style="width:9%">{{ __('Unit') }}</th>
                <th class="n" style="width:13%">{{ __('Rate') }}</th>
                <th class="n" style="width:15%">{{ __('Amount') }}</th>
                @if ($notes)
                    <th style="width:16%">{{ __('Note') }}</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>{{ $line['item'] }}</td>
                    @if ($sizes)
                        <td>{{ $line['size'] !== '' ? $line['size'] : '—' }}</td>
                    @endif
                    <td class="n">{{ $line['qty'] }}</td>
                    <td>{{ $line['unit'] }}</td>
                    <td class="n">{{ Money::rupees((float) $line['rate']) }}</td>
                    <td class="n">{{ Money::rupees((float) $line['amount']) }}</td>
                    @if ($notes)
                        <td>{{ $line['notes'] }}</td>
                    @endif
                </tr>
            @endforeach
            <tr class="total">
                <td colspan="{{ $sizes ? 6 : 5 }}" class="n">{{ __('Total') }}</td>
                <td class="n">{{ Money::rupees((float) $order->total_amount) }}</td>
                @if ($notes)
                    <td></td>
                @endif
            </tr>
        </tbody>
    </table>

    @if ($order->notes)
        <div class="narr">
            <span class="k">{{ __('Note') }}</span><br>
            {{ $order->notes }}
        </div>
    @endif

    <div class="narr small">{{ __('Please send the bill with the goods, and write this order number on it.') }}</div>

    <table class="sign">
        <tr>
            <td>
                <div style="height: 5mm;">{{ $order->creator?->name }}</div>
                <div class="rule">{{ __('Ordered by') }}</div>
            </td>
            <td>
                <div style="height: 5mm;">{{ $order->approver?->name }}</div>
                <div class="rule">{{ __('Passed by') }}</div>
            </td>
        </tr>
    </table>

    <div class="foot">{{ __('Printed :at', ['at' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
