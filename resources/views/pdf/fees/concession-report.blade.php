{{--
    Concessions and waivers as a PDF - the list on Reports -> Concessions and
    waivers, as the filters leave it. Drawn from the same rows the screen
    shows (FeeConcessionReportService::rowsFor) and the same totals
    (summary()). A4 on its side.
--}}
@php use App\Support\Fees\Money; @endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Concessions and waivers') }}</title>
    <style>
        @page { margin: 10mm 10mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 8px; color: #1f2328; }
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
        .grid th { text-align: left; font-weight: bold; background: #faf8f5; padding: 4px; border-bottom: 1px solid #1f2328; }
        .grid td { padding: 4px; border-bottom: 1px solid #e6e2dc; vertical-align: top; }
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

<div class="band">{{ __('Concessions and waivers') }}</div>
<div class="period">{{ $filters }}</div>

<table class="totals">
    <tr>
        @foreach ($kinds as $code => $label)
            <td><div class="k">{{ __($label) }}</div><div class="v">{{ Money::rupees($summary[$code]) }}</div></td>
        @endforeach
        <td><div class="k">{{ __('Total relief') }}</div><div class="v">{{ Money::rupees($summary['total']) }}</div></td>
        <td><div class="k">{{ __('Students') }}</div><div class="v">{{ number_format($summary['students']) }}</div></td>
    </tr>
</table>
@if ($summary['pending'] > 0)
    <div class="period">{{ trans_choice('{1}1 concession is waiting for approval and is not counted.|[2,*]:count concessions are waiting for approval and are not counted.', $summary['pending'], ['count' => $summary['pending']]) }}</div>
@endif

@if ($entries->isEmpty())
    <p class="empty">{{ __('No concessions or waivers in this range.') }}</p>
@else
<table class="grid">
    <thead>
        <tr>
            <th>#</th>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Student') }}</th>
            <th>{{ __('Class') }}</th>
            <th>{{ __('Fee head') }}</th>
            <th>{{ __('Instalment') }}</th>
            <th>{{ __('Type') }}</th>
            <th style="text-align: right">{{ __('Amount') }}</th>
            <th>{{ __('Reason') }}</th>
            <th>{{ __('Given by') }}</th>
            <th>{{ __('Approved by') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($entries as $entry)
            @php $row = $rows[$entry->id]; @endphp
            <tr class="{{ $row['reversed'] ? 'void' : '' }}">
                <td class="n muted">{{ $loop->iteration }}</td>
                <td class="n">{{ $row['date']->format('d/m/Y') }}</td>
                <td>{{ $row['student'] }}<br><span class="muted">{{ $row['admission_no'] }}</span></td>
                <td class="n">{{ $row['class'] }}</td>
                <td>{{ $row['head'] }}</td>
                <td>{{ $row['instalment'] }}</td>
                <td>{{ $row['kind_label'] }}@if ($row['reversed'])<br>{{ __('Reversed') }}@endif</td>
                <td class="r">{{ Money::group($row['amount']) }}</td>
                <td>{{ $row['reason'] }}</td>
                <td>{{ $row['given_by'] }}</td>
                <td>{{ $row['approved_by'] }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="7">{{ __('Total') }}</td>
            <td class="r">{{ Money::group(($listSummary ?? $summary)['total']) }}</td>
            <td colspan="3"></td>
        </tr>
    </tfoot>
</table>
@endif

<div class="foot">{{ __('Printed :when', ['when' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
