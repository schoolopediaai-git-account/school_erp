{{--
    An account report as a PDF (M10-07). Drawn from AccountReportService::table(),
    the same rows the screen shows. Amounts in Indian grouping without the rupee
    sign (the heading says the column is money); totals bold with a rule above.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $table['title'] }}</title>
    <style>
        @page { margin: 10mm 10mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: {{ $small ? '7px' : '8.5px' }}; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        .school { text-align: center; }
        .school .name { font-size: 14px; font-weight: bold; letter-spacing: .02em; }
        .school .line { font-size: 7.5px; color: #5f6770; margin-top: 1px; }

        .band { margin-top: 6px; padding: 4px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .08em; }
        .period { text-align: center; font-size: 8px; color: #5f6770; margin-top: 3px; }

        .summary { margin-top: 8px; }
        .summary td { padding: 3px 6px; border: 1px solid #d9d4cc; vertical-align: top; }
        .summary .k { font-size: 6.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }
        .summary .v { font-weight: bold; font-size: 9px; }

        .grid { margin-top: 8px; }
        .grid th { background: #f1ede8; font-size: 6.5px; text-transform: uppercase; letter-spacing: .04em; text-align: left; padding: 4px 4px; border-bottom: 1px solid #1f2328; }
        .grid td { padding: 3px 4px; border-bottom: 1px solid #e6e2dc; vertical-align: top; }
        .grid .r { text-align: right; white-space: nowrap; }
        .grid tr.heading td { font-weight: bold; text-transform: uppercase; letter-spacing: .05em; background: #faf8f5; padding-top: 6px; }
        .grid tr.group td { font-weight: bold; color: #5f4a3a; }
        .grid tr.row td.first { padding-left: 12px; }
        .grid tr.subtotal td { font-weight: bold; border-top: 1px solid #9aa0a6; }
        .grid tr.total td { font-weight: bold; border-top: 1px solid #1f2328; border-bottom: 2px solid #1f2328; background: #faf8f5; }
        .grid tr.note td { color: #5f6770; font-style: italic; }
        .grid tr.cancelled td { color: #8b9096; }

        .grid tr.d1 td.first { padding-left: 14px; }
        .grid tr.d2 td.first { padding-left: 22px; }
        .grid tr.d3 td.first, .grid tr.d4 td.first { padding-left: 30px; }
        .grid tr.row.d1 td, .grid tr.row.d2 td, .grid tr.row.d3 td, .grid tr.row.d4 td { font-style: italic; }

        /* Tally's two sides (Balance Sheet, Income & Expenditure, Funds Flow). */
        .tform { margin-top: 8px; table-layout: fixed; }
        .tform > tbody > tr > td.side { width: 50%; vertical-align: top; padding: 0; }
        .tform > tbody > tr > td.side + td.side { border-left: 1px solid #1f2328; }
        .tform .grid { margin-top: 0; }
        .tform .sidetotal td { font-weight: bold; border-top: 1px solid #1f2328; border-bottom: 2px solid #1f2328; background: #faf8f5; padding: 4px; }

        .foot { margin-top: 6px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
@php
    $money = fn (?string $v) => $v === null || $v === '' ? '' : (str_starts_with($v, '-') ? '−' : '').\App\Support\Fees\Money::group(abs((float) $v));
    // Tally's way for a balance: the amount and its side, "12,500.00 Dr".
    $balance = fn (?string $v) => $v === null || $v === '' ? '' : \App\Services\Accounts\LedgerBalanceService::drCr($v);
    $cell = fn (array $col, ?string $v) => ($col['money'] ?? false) ? $money($v) : (($col['balance'] ?? false) ? $balance($v) : $v);
@endphp

{{-- The open company's own letterhead when it has one, else the school's (multi-company plan §5.2). --}}
@php $heading = \App\Support\Printing\Letterhead::forOpenCompany($school); @endphp
{{-- The school's print header image (Settings → School details) when it has one, else the header made from the details. --}}
@if ($heading['image'])
    @include('pdf.partials.header-image', ['image' => $heading['image'], 'width' => $pageWidth ?? 190, 'max' => 30, 'alt' => $heading['name']])
@else
    <div class="school">
        @if ($heading['logo'])<img src="{{ $heading['logo'] }}" alt="" style="float: left; max-height: 44px; max-width: 60px;">@endif
        <div class="name">{{ $heading['name'] }}</div>
        @foreach ($heading['lines'] as $line)
            <div class="line">{{ $line }}</div>
        @endforeach
    </div>
@endif

<div class="band">{{ $table['title'] }}</div>
<div class="period">{{ $table['period'] }}</div>

@if ($table['summary'] !== [])
    <table class="summary">
        <tr>
            @foreach ($table['summary'] as $tile)
                <td>
                    <div class="k">{{ $tile['label'] }}</div>
                    <div class="v">
                        @if ($tile['amount'] !== null)
                            {{ $money($tile['amount']) }} {{ $tile['side'] ? $tile['text'] : '' }}
                        @else
                            {{ $tile['text'] }}
                        @endif
                    </div>
                </td>
            @endforeach
        </tr>
    </table>
@endif

@if (! empty($table['tform']))
    @foreach ($table['tform'] as $part)
        <table class="tform">
            <tr>
                @foreach (['left', 'right'] as $sideKey)
                    @php $side = $part[$sideKey]; @endphp
                    <td class="side">
                        <table class="grid">
                            <thead>
                                <tr><th>{{ $side['label'] }}</th><th class="r">{{ __('Amount') }}</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($side['rows'] as $row)
                                    <tr class="{{ $row['kind'] }} d{{ min(4, (int) ($row['depth'] ?? 0)) }}">
                                        <td class="first">{{ $row['cells'][0] }}</td>
                                        <td class="r">{{ $money($row['cells'][1] ?? null) }}</td>
                                    </tr>
                                @endforeach
                                <tr class="sidetotal"><td>{{ __('Total') }}</td><td class="r">{{ $money($side['total']) }}</td></tr>
                            </tbody>
                        </table>
                    </td>
                @endforeach
            </tr>
        </table>
    @endforeach
@else
<table class="grid">
    <thead>
        <tr>
            @foreach ($table['columns'] as $col)
                <th class="{{ $col['align'] === 'right' ? 'r' : '' }}">{{ $col['label'] }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @foreach ($table['rows'] as $row)
            <tr class="{{ $row['kind'] }} {{ $row['status'] === 'cancelled' ? 'cancelled' : '' }} d{{ min(4, (int) ($row['depth'] ?? 0)) }}">
                @foreach ($row['cells'] as $i => $value)
                    @php $col = $table['columns'][$i] ?? ['align' => 'left', 'money' => false]; @endphp
                    <td class="{{ $col['align'] === 'right' ? 'r' : '' }} {{ $i === 0 ? 'first' : '' }}">{{ $cell($col, $value) }}</td>
                @endforeach
            </tr>
        @endforeach
    </tbody>
</table>
@endif

<div class="foot">{{ __('Printed :at. Amounts in rupees. Cancelled vouchers and their reversals are both shown; together they come to zero.', ['at' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
