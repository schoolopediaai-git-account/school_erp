{{--
    TC fee adjustments as a PDF - the list on Reports -> TC fee adjustments,
    as the filters leave it. Drawn from the same rows the screen shows
    (TcFeeAdjustmentReportService::rowsFor) and the same totals (summary()).
    A4 on its side.
--}}
@php use App\Support\Fees\Money; @endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('TC fee adjustments') }}</title>
    <style>
        @page { margin: 10mm 10mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 7.5px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }
        .school { text-align: center; }
        .school .name { font-size: 14px; font-weight: bold; }
        .school .line { font-size: 7.5px; color: #5f6770; margin-top: 1px; }
        .band { margin-top: 6px; padding: 4px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .08em; }
        .period { text-align: center; font-size: 8px; color: #5f6770; margin-top: 3px; }
        .totals { margin-top: 8px; }
        .totals td { padding: 4px; border: 1px solid #e6e2dc; text-align: center; }
        .totals .k { font-size: 7px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }
        .totals .v { font-size: 10px; font-weight: bold; margin-top: 2px; }
        .grid { margin-top: 10px; }
        .grid th { text-align: left; font-weight: bold; background: #faf8f5; padding: 3px; border-bottom: 1px solid #1f2328; }
        .grid td { padding: 3px; border-bottom: 1px solid #e6e2dc; vertical-align: top; }
        .grid .n { white-space: nowrap; }
        .grid .r { text-align: right; white-space: nowrap; }
        .grid .muted { color: #5f6770; }
        .grid .void td { color: #8b9096; }
        .grid .void .r { text-decoration: line-through; }
        .grid tfoot td { font-weight: bold; border-top: 1px solid #1f2328; border-bottom: 0; }
        .empty { margin-top: 14px; text-align: center; color: #5f6770; }
        .foot { margin-top: 8px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
{{-- The school's print header image (Settings → School details) when it has one, else the header made from the details. --}}
@if (! empty($letterheadImage))
    @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => 277, 'max' => 30, 'alt' => $school?->name])
@else
    <div class="school">
        <div class="name">{{ $school?->name }}</div>
        @foreach ($letterhead as $line)
            <div class="line">{{ $line }}</div>
        @endforeach
    </div>
@endif

<div class="band">{{ __('TC fee adjustments') }}</div>
<div class="period">{{ $filters }}</div>

<table class="totals">
    <tr>
        <td><div class="k">{{ __('Students') }}</div><div class="v">{{ number_format($summary['students']) }}</div></td>
        @foreach ($money as $column => $label)
            <td><div class="k">{{ __($label) }}</div><div class="v">{{ Money::rupees($summary[$column]) }}</div></td>
        @endforeach
    </tr>
</table>

@if ($rows === [])
    <p class="empty">{{ __('No TC fee adjustments in this range.') }}</p>
@else
<table class="grid">
    <thead>
        <tr>
            <th>#</th>
            <th>{{ __('Student') }}</th>
            <th>{{ __('Adm. no') }}</th>
            <th>{{ __('Class') }}</th>
            <th>{{ __('Section') }}</th>
            <th>{{ __('TC taken on') }}</th>
            @foreach ($money as $label)
                <th style="text-align: right">{{ __($label) }}</th>
            @endforeach
            <th>{{ __('Reason') }}</th>
            <th>{{ __('Done by') }}</th>
            <th>{{ __('TC no.') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($rows as $row)
            <tr class="{{ $row['undone'] ? 'void' : '' }}">
                <td class="n muted">{{ $loop->iteration }}</td>
                <td>{{ $row['student'] }}@if ($row['rte']) ({{ __('RTE') }})@endif</td>
                <td class="n">{{ $row['admission_no'] }}</td>
                <td class="n">{{ $row['class'] }}</td>
                <td class="n">{{ $row['section'] }}</td>
                <td class="n">{{ $row['date']->format('d/m/Y') }}</td>
                @foreach ($money as $column => $label)
                    <td class="r">{{ Money::group($row[$column]) }}</td>
                @endforeach
                <td>
                    {{ $row['reason'] }}
                    @if ($row['undone'])
                        <br>{{ __('Undone :date — :reason', ['date' => $row['undone_on']?->format('d M Y') ?? '', 'reason' => $row['undo_reason']]) }}
                    @endif
                </td>
                <td>{{ $row['done_by'] }}</td>
                <td class="n">{{ $row['tc_no'] }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="6">{{ __('Total') }}</td>
            @foreach ($money as $column => $label)
                <td class="r">{{ Money::group($summary[$column]) }}</td>
            @endforeach
            <td colspan="3"></td>
        </tr>
    </tfoot>
</table>
@endif

<div class="foot">{{ __('Printed :when', ['when' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
