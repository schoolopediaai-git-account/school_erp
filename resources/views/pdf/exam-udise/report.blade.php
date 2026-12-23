{{--
    UDISE exam report (UdiseReportService): the old ERP's list - a line a
    student with the exam total and percentage, sorted by name - then the
    counts the UDISE+ return asks for, and the footnotes that define them.
    Landscape: the list and the count tables both need the width.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $report['title'] }}</title>
    <style>
        @page { margin: 10mm 10mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }
        .title { margin: 2px 0 2px; padding: 5px 0 3px; text-align: center; font-size: 12px; font-weight: bold; text-transform: uppercase; letter-spacing: .06em; }
        .sub { margin: 0 0 8px; padding-bottom: 5px; border-bottom: 1px solid #c9ccd1; text-align: center; font-size: 9px; color: #5f6770; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 3px 4px; }
        .grid th { background: #f1ede8; font-size: 7.5px; text-transform: uppercase; letter-spacing: .03em; }
        .grid .n { text-align: center; }
        .grid .r { text-align: right; }
        .grid tbody tr:nth-child(even) td { background: #faf8f5; }
        .grid tr.total td { font-weight: bold; background: #f1ede8; }
        .muted { color: #5f6770; }
        h2 { margin: 10px 0 4px; font-size: 10px; text-transform: uppercase; letter-spacing: .06em; }
        .counts { width: 100%; page-break-inside: avoid; }
        .counts > tbody > tr > td { vertical-align: top; padding: 0 6px 0 0; }
        .notes { margin: 8px 0 0; padding-left: 14px; font-size: 7.8px; color: #5f6770; }
        .notes li { margin-bottom: 1px; }
    </style>
</head>
<body>
@php
    $n = fn ($v) => $v === null ? '—' : \App\Services\ExamSheetService::number((float) $v);
    $results = \App\Services\UdiseReportService::resultLabels();
    // The made-up letterhead already prints the UDISE code under the name.
    $aside = __('Session :s', ['s' => $report['session']]);
@endphp

@include('pdf.partials.letterhead', ['letterhead' => $letterhead, 'aside' => $aside])

<div class="title">{{ $report['title'] }}</div>
<div class="sub">
    {{ __('Exams') }}: {{ $report['exams']->pluck('name')->implode(' + ') }}
    · {{ trans_choice('{0}No students|{1}One student|[2,*]:count students', $report['summary']['students'], ['count' => $report['summary']['students']]) }}
    @if ($letterhead['image'] && $school?->udise_code) · {{ __('UDISE code :code', ['code' => $school->udise_code]) }} @endif
</div>

<table class="grid">
    <thead>
        <tr>
            <th class="n" style="width: 64px;">{{ __('Admission Id') }}</th>
            <th class="n" style="width: 70px;">{{ __('Class / Section') }}</th>
            <th style="text-align: left;">{{ __('Name') }}</th>
            <th class="n" style="width: 64px;">{{ __('Attendance') }}</th>
            <th class="n" style="width: 90px;">{{ __('House') }}</th>
            <th class="n" style="width: 70px;">{{ __('Exam Total') }}</th>
            <th class="n" style="width: 62px;">{{ __('Percentage') }}</th>
            <th class="n" style="width: 56px;">{{ __('Gender') }}</th>
            <th class="n" style="width: 64px;">{{ __('Category') }}</th>
            <th class="n" style="width: 70px;">{{ __('Result') }}</th>
        </tr>
    </thead>
    <tbody data-pv-section="Students">
        @forelse ($report['rows'] as $row)
            <tr>
                <td class="n">{{ $row['admission_no'] ?? '—' }}</td>
                <td class="n">{{ $row['class_section'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td class="n">{{ $row['attendance'] !== '' ? $row['attendance'] : '—' }}</td>
                <td class="n">{{ $row['house'] ?? '—' }}</td>
                <td class="r">{{ $n($row['total']) }} <span class="muted">/ {{ $row['max'] }}</span></td>
                <td class="r">{{ \App\Services\UdiseReportService::percentText($row['percent']) }}</td>
                <td class="n">{{ $row['gender'] ?? '—' }}</td>
                <td class="n">{{ $row['category'] ?? '—' }}</td>
                <td class="n">{{ $results[$row['result']] }}</td>
            </tr>
        @empty
            <tr><td colspan="10" class="n muted">{{ __('No students in this class for these exams.') }}</td></tr>
        @endforelse
    </tbody>
</table>

{{-- Each count table is kept whole on one page, with its heading. --}}
<div>
    <table class="counts" data-pv-section="Count tables">
        <tr>
            @foreach (['appeared' => __('Appeared'), 'passed' => __('Passed')] as $key => $label)
                <td style="width: 50%;">
                    <h2>{{ $label }} — {{ __('by gender and social category') }}</h2>
                    <table class="grid">
                        <thead>
                            <tr>
                                <th style="text-align: left;">{{ __('Gender') }}</th>
                                @foreach (\App\Services\UdiseReportService::categoryColumns() as $c)
                                    <th class="n">{{ $c }}</th>
                                @endforeach
                                <th class="n">{{ __('Total') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ([...\App\Services\UdiseReportService::genderColumns(), 'TOTAL' => __('Total')] as $g => $gLabel)
                                <tr @class(['total' => $g === 'TOTAL'])>
                                    <td>{{ $gLabel }}</td>
                                    @foreach ($report[$key][$g] as $count)
                                        <td class="n">{{ $count }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </td>
            @endforeach
        </tr>
    </table>

    <table class="counts" data-pv-section="Count tables">
        <tr>
            <td style="width: 50%;">
                <h2>{{ __('Passed, by percentage') }}</h2>
                <table class="grid">
                    <thead>
                        <tr>
                            <th style="text-align: left;">{{ __('Percentage') }}</th>
                            @foreach (\App\Services\UdiseReportService::genderColumns() as $g)
                                <th class="n">{{ $g }}</th>
                            @endforeach
                            <th class="n">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ([...\App\Services\UdiseReportService::bandLabels(), 'TOTAL' => __('Total')] as $b => $bLabel)
                            <tr @class(['total' => $b === 'TOTAL'])>
                                <td>{{ $bLabel }}</td>
                                @foreach ($report['bands'][$b] as $count)
                                    <td class="n">{{ $count }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </td>
            <td style="width: 50%;">
                <h2>{{ __('Summary') }}</h2>
                <table class="grid">
                    <tbody>
                        <tr><td>{{ __('Students on the list') }}</td><td class="n">{{ $report['summary']['students'] }}</td></tr>
                        <tr><td>{{ __('Appeared') }}</td><td class="n">{{ $report['summary']['appeared'] }}</td></tr>
                        <tr><td>{{ __('Passed') }}</td><td class="n">{{ $report['summary']['passed'] }}</td></tr>
                        <tr><td>{{ __('Not passed') }}</td><td class="n">{{ $report['summary']['failed'] }}</td></tr>
                        <tr><td>{{ __('Incomplete') }}</td><td class="n">{{ $report['summary']['incomplete'] }}</td></tr>
                        <tr><td>{{ __('Not appeared') }}</td><td class="n">{{ $report['summary']['not_appeared'] }}</td></tr>
                    </tbody>
                </table>
            </td>
        </tr>
    </table>

    <ol class="notes">
        @foreach ($notes as $note)
            <li>{{ $note }}</li>
        @endforeach
    </ol>
</div>
</body>
</html>
