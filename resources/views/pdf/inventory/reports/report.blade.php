{{--
    A store report as a PDF (M19-13). Drawn from StockReportService::report(),
    the same rows the screen shows. Quantities without trailing zeros, money in
    Indian grouping without the rupee sign (the heading says the column is
    money); a group's name on a row of its own, totals bold with a rule above.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $table['title'] }}</title>
    <style>
        @page { margin: 10mm 10mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #1f2328; }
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
        .grid tr.row td.first { padding-left: 12px; }
        .grid tr.opening td { color: #5f6770; font-style: italic; }
        .grid tr.subtotal td { font-weight: bold; border-top: 1px solid #9aa0a6; }
        .grid tr.total td { font-weight: bold; border-top: 1px solid #1f2328; border-bottom: 2px solid #1f2328; background: #faf8f5; }
        .grid tr.danger td.first { color: #9a2a1f; }

        .note { margin-top: 6px; font-size: 7.5px; color: #5f6770; }
        .foot { margin-top: 6px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
@php
    use App\Services\Inventory\StockListService;
    use App\Support\Fees\Money;

    $show = function (?string $v, string $type): string {
        if ($v === null || $v === '') {
            return '';
        }

        return match ($type) {
            'qty' => StockListService::qty($v),
            'money' => (str_starts_with($v, '-') ? '−' : '').Money::group(abs((float) $v)),
            default => $v,
        };
    };
    $width = count($table['columns']);
@endphp

{{-- The school's print header image (Settings → School details) when it has one, else the header made from the details. --}}
@if (! empty($letterheadImage))
    @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => $pageWidth ?? 190, 'max' => 30, 'alt' => $school?->name])
@else
    <div class="school">
        <div class="name">{{ $school?->name }}</div>
        @foreach ($letterhead as $line)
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
                    <div class="v">{{ $show($tile['value'], $tile['type']) }}{{ $tile['unit'] ? ' '.$tile['unit'] : '' }}</div>
                </td>
            @endforeach
        </tr>
    </table>
@endif

@if ($table['rows'] === [])
    <p class="note">{{ $table['empty'] }}</p>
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
                <tr class="{{ $row['kind'] }} {{ $row['tone'] ?? '' }}">
                    @if ($row['kind'] === 'heading')
                        <td colspan="{{ $width }}">{{ $row['cells'][0] }}</td>
                    @else
                        @foreach ($table['columns'] as $i => $col)
                            <td class="{{ $col['align'] === 'right' ? 'r' : '' }} {{ $i === 0 ? 'first' : '' }}">{{ $show($row['cells'][$i] ?? null, $col['type']) }}</td>
                        @endforeach
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
@endif

@if ($table['note'])
    <p class="note">{{ $table['note'] }}</p>
@endif
<div class="foot">{{ __('Printed :at.', ['at' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
