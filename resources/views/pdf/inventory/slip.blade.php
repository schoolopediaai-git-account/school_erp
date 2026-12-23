{{--
    The Stock out slip (parchi, M19-23): school, number, date, to whom, the
    lines (item, size, how many, unit) and signature lines for the person who
    gave and the person who received. A5 - half an A4 sheet. No money: the
    receiver signs for things, not for their value. Same print styling as the
    voucher and the fee receipt. Data from StockSlipController::data().
--}}
@php
    $moving = $entry->type === \App\Models\Inventory\StockEntry::TRANSFER;
    $sizes = collect($lines)->contains(fn ($l) => $l['size'] !== '');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Slip :no', ['no' => $entry->number]) }}</title>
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
        .grid .note { font-size: 7.5px; color: #5f6770; }

        .narr { margin-top: 6px; }
        .narr .k { font-size: 7px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }

        .stamp { margin-top: 8px; padding: 4px 5px; border: 1px solid #b3261e; color: #b3261e; font-weight: bold; text-align: center; letter-spacing: .08em; text-transform: uppercase; }

        .sign { margin-top: 16mm; }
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

    <div class="band">{{ $title }}</div>

    <table class="meta">
        <tr>
            <td class="k">{{ __('Slip no.') }}</td>
            <td class="v">{{ $entry->number }}</td>
            <td class="k">{{ __('Date') }}</td>
            <td class="v">{{ $entry->entry_date->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <td class="k">{{ $moving ? __('From store') : __('Given to') }}</td>
            <td class="v">{{ $moving ? $from : $to }}</td>
            <td class="k">{{ $moving ? __('To store') : __('From store') }}</td>
            <td class="v">{{ $moving ? $to : $from }}</td>
        </tr>
    </table>

    <table class="grid">
        <thead>
            <tr>
                <th style="width:6%">#</th>
                <th>{{ __('Item') }}</th>
                @if ($sizes)
                    <th style="width:13%">{{ __('Size') }}</th>
                @endif
                <th class="n" style="width:13%">{{ __('Qty') }}</th>
                <th style="width:11%">{{ __('Unit') }}</th>
                @if ($backBy)
                    <th style="width:16%">{{ __('Back by') }}</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>
                        {{ $line['item'] }}
                        @if ($line['notes'])
                            <div class="note">{{ $line['notes'] }}</div>
                        @endif
                    </td>
                    @if ($sizes)
                        <td>{{ $line['size'] !== '' ? $line['size'] : '—' }}</td>
                    @endif
                    <td class="n">{{ $line['qty'] }}</td>
                    <td>{{ $line['unit'] }}</td>
                    @if ($backBy)
                        <td>{{ $line['back_by'] ?? '—' }}</td>
                    @endif
                </tr>
            @endforeach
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
            {{ __('Corrected - this entry was undone') }}
            @if ($entry->reversedBy)
                ({{ $entry->reversedBy->number }})
            @endif
        </div>
    @endif

    <table class="sign">
        <tr>
            <td>
                <div style="height: 4mm;">{{ $entry->creator?->name }}</div>
                <div class="rule">{{ __('Given by') }}</div>
            </td>
            <td>
                <div style="height: 4mm;"></div>
                <div class="rule">{{ __('Received by (signature)') }}</div>
            </td>
        </tr>
    </table>

    <div class="foot">{{ __('Printed :at', ['at' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
