{{--
    The receipt of a sale to a student paid now (M19-26, §5.3): school,
    receipt number (the entry's), date, the student, the lines (item, size,
    how many, price, amount), the total and how it was paid. A5 - half an A4
    sheet; same print styling as the Stock out slip. Data from
    StockSlipController::receiptData().
--}}
@php
    use App\Support\Fees\Money;

    $sizes = collect($lines)->contains(fn ($l) => $l['size'] !== '');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Receipt :no', ['no' => $entry->number]) }}</title>
    <style>
        @page { margin: 10mm 10mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 9px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        .school { text-align: center; }
        .school .name { font-size: 13px; font-weight: bold; letter-spacing: .02em; }
        .school .line { font-size: 7.5px; color: #5f6770; margin-top: 1px; }

        .band { margin-top: 6px; padding: 3px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .10em; }

        .meta { margin-top: 7px; }
        .meta td { padding: 2px 0; vertical-align: top; }
        .meta .k { width: 17%; font-size: 7px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }
        .meta .v { width: 33%; font-weight: bold; }

        .grid { margin-top: 8px; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 4px 5px; }
        .grid th { background: #f1ede8; font-size: 7px; text-transform: uppercase; letter-spacing: .04em; text-align: left; }
        .grid .n { text-align: right; }
        .grid .total td { font-weight: bold; background: #f1ede8; }

        .narr { margin-top: 6px; }
        .narr .k { font-size: 7px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }

        .stamp { margin-top: 8px; padding: 4px 5px; border: 1px solid #b3261e; color: #b3261e; font-weight: bold; text-align: center; letter-spacing: .08em; text-transform: uppercase; }

        .sign { margin-top: 14mm; }
        .sign td { width: 50%; padding: 0 8px; font-size: 7.5px; color: #5f6770; text-align: center; vertical-align: top; }
        .sign .rule { border-top: 1px solid #1f2328; padding-top: 3px; }

        .foot { margin-top: 6px; font-size: 6.5px; color: #8b9096; }
    </style>
</head>
<body>
    {{-- The school's print header image (Settings → School details) when it has one, else the header made from the details. --}}
    @if (! empty($letterheadImage))
        @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => 128, 'max' => 24, 'fit' => true, 'alt' => $school?->name])
    @else
        <div class="school">
            <div class="name">{{ $school?->name }}</div>
            @foreach ($letterhead as $line)
                <div class="line">{{ $line }}</div>
            @endforeach
        </div>
    @endif

    <div class="band">{{ __('Store receipt') }}</div>

    <table class="meta">
        <tr>
            <td class="k">{{ __('Receipt no.') }}</td>
            <td class="v">{{ $entry->number }}</td>
            <td class="k">{{ __('Date') }}</td>
            <td class="v">{{ $entry->entry_date->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <td class="k">{{ __('Student') }}</td>
            <td class="v">{{ $student }}</td>
            <td class="k">{{ __('Adm. no') }}</td>
            <td class="v">{{ $admissionNo }}</td>
        </tr>
        <tr>
            <td class="k">{{ __('Paid by') }}</td>
            <td class="v">{{ $mode }}</td>
            <td class="k">{{ $entry->payment_ref ? __('Reference') : '' }}</td>
            <td class="v">{{ $entry->payment_ref }}</td>
        </tr>
    </table>

    <table class="grid">
        <thead>
            <tr>
                <th style="width:6%">#</th>
                <th>{{ __('Item') }}</th>
                @if ($sizes)
                    <th style="width:11%">{{ __('Size') }}</th>
                @endif
                <th class="n" style="width:10%">{{ __('Qty') }}</th>
                <th style="width:9%">{{ __('Unit') }}</th>
                <th class="n" style="width:15%">{{ __('Price') }}</th>
                <th class="n" style="width:17%">{{ __('Amount') }}</th>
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
                </tr>
            @endforeach
            <tr class="total">
                <td colspan="{{ $sizes ? 6 : 5 }}" class="n">{{ __('Total') }}</td>
                <td class="n">{{ Money::rupees((float) $entry->total_amount) }}</td>
            </tr>
        </tbody>
    </table>

    @if ($entry->notes)
        <div class="narr">
            <span class="k">{{ __('Note') }}</span><br>
            {{ $entry->notes }}
        </div>
    @endif

    @if ($entry->isReversed())
        <div class="stamp">
            {{ __('Corrected - this sale was undone') }}
            @if ($entry->reversedBy)
                ({{ $entry->reversedBy->number }})
            @endif
        </div>
    @endif

    <table class="sign">
        <tr>
            <td>
                <div style="height: 4mm;">{{ $entry->creator?->name }}</div>
                <div class="rule">{{ __('Received by (store)') }}</div>
            </td>
            <td>
                <div style="height: 4mm;"></div>
                <div class="rule">{{ __('Items received (signature)') }}</div>
            </td>
        </tr>
    </table>

    <div class="foot">{{ __('Printed :at', ['at' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
