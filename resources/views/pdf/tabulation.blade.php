{{--
    Tabulation sheet (M12-05). The office's own sheet: one class across a
    landscape page, a student a row and a subject a column, read from the
    stored results - the same numbers the report cards are printed from.

    A class with many subjects gets a narrow page, so the subject headings are
    printed short (the code) with a key underneath.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Tabulation sheet') }}</title>
    <style>
        @page { margin: 10mm 8mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }
        .muted { color: #5f6770; }
        .title { margin: 2px 0 8px; padding: 5px 0; border-bottom: 1px solid #c9ccd1; text-align: center; font-size: 12px; font-weight: bold; text-transform: uppercase; letter-spacing: .08em; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 3px 4px; }
        .grid th { background: #f1ede8; font-size: 7.5px; text-transform: uppercase; letter-spacing: .03em; }
        .grid td.n, .grid th.n { text-align: center; }
        .grid th.repeat { border: 0 !important; background: transparent !important; padding: 0 0 4px !important; font-size: 10px; font-weight: normal; text-transform: none; letter-spacing: 0; text-align: center; }
        .grid th.repeat td, .grid th.repeat th { border: 0 !important; background: transparent !important; height: auto !important; }
        .grid tbody tr:nth-child(even) td { background: #faf8f5; }
        .fail { color: #b3261e; font-weight: bold; }
        .key { margin-top: 8px; font-size: 8px; color: #5f6770; }
        .foot { margin-top: 10px; }
        .foot td { border: 1px solid #b9bdc3; padding: 5px; text-align: center; }
        .foot .k { font-size: 7.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .03em; }
        .foot .v { font-size: 12px; font-weight: bold; }
        .sign { margin-top: 34px; }
        .sign td { width: 33%; text-align: center; padding-top: 4px; border-top: 1px solid #1f2328; font-size: 8.5px; }
    </style>
</head>
<body>
@php
    $n = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    $where = $sheet['class']?->name.($sheet['section'] ? ' — '.$sheet['section']->name : '');
@endphp

<table class="grid">
    <thead>
        {{-- The letterhead in the table's head, so it prints again at the top of every page the sheet runs to, as the old ERP's sheets did (owner, 2026-12-06). --}}
        <tr><th class="repeat" colspan="{{ 2 + ($sheet['section'] ? 0 : 1) + count($sheet['columns']) + 5 }}" data-pv-section="Letterhead">
            @include('pdf.partials.letterhead', ['letterhead' => $letterhead, 'pageWidth' => 277, 'aside' => __('Session :s', ['s' => $sheet['session']])])
            <div class="title">
                {{ __('Tabulation sheet') }} · {{ $sheet['setup']->title() }} · {{ $where }}
                @if ($letterhead['image'])
                    <span style="font-weight: normal; font-size: 9px;">· {{ __('Session :s', ['s' => $sheet['session']]) }}</span>
                @endif
            </div>
        </th></tr>
        <tr>
            <th class="n" style="width: 24px;">{{ __('Roll') }}</th>
            <th style="text-align: left;">{{ __('Student') }}</th>
            @if (! $sheet['section'])
                <th class="n" style="width: 26px;">{{ __('Sec') }}</th>
            @endif
            @foreach ($sheet['columns'] as $column)
                <th class="n">{{ $column['code'] }}</th>
            @endforeach
            <th class="n">{{ __('Total') }}</th>
            <th class="n">%</th>
            <th class="n">{{ __('Grade') }}</th>
            <th class="n">{{ __('Rank') }}</th>
            <th class="n">{{ __('Result') }}</th>
        </tr>
    </thead>
    <tbody data-pv-section="Marks">
        @foreach ($sheet['rows'] as $row)
            @php $result = $row['result']; @endphp
            <tr>
                <td class="n">{{ $row['roll'] ?? '—' }}</td>
                <td>{{ $row['student']?->fullName() ?? '—' }}</td>
                @if (! $sheet['section'])
                    <td class="n">{{ $row['section']?->name ?? '—' }}</td>
                @endif
                @foreach ($row['cells'] as $cell)
                    <td class="n @if ($cell && $cell['passed'] === false) fail @endif">
                        @if (! $cell)
                            —
                        @elseif ($cell['absent'])
                            {{ __('AB') }}
                        @elseif ($cell['graded'])
                            {{ $cell['grade'] ?? '—' }}
                        @elseif (($cell['in_total'] ?? true) === false && ($cell['grade'] ?? null) !== null)
                            {{-- Marks-or-grade marks read on a scale with percentages: the grade. --}}
                            {{ $cell['grade'] }}
                        @elseif (($cell['in_total'] ?? true) === false)
                            {{-- Marks-or-grade marks: shown, never in the total. --}}
                            {{ $n($cell['obtained']) }}†
                        @else
                            {{ $n($cell['obtained']) }}@if (($cell['counted'] ?? true) === false)*@endif
                        @endif
                    </td>
                @endforeach
                <td class="n">{{ $n($result->obtained) }}/{{ $n($result->max) }}</td>
                <td class="n">{{ $result->percent === null ? '—' : $n($result->percent) }}</td>
                <td class="n">{{ $result->grade ?? '—' }}</td>
                <td class="n">{{ $result->rank ?? '—' }}</td>
                <td class="n @if (! in_array($result->status, [\App\Models\Result::PASS], true)) fail @endif">{{ $result->statusLabel() }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

{{-- What each column heading stands for, and what it is out of. --}}
<div class="key">
    <strong>{{ __('Subjects') }}:</strong>
    @foreach ($sheet['columns'] as $column)
        {{ $column['code'] }} — {{ $column['name'] }}@if (! $column['graded'] && $column['max'] !== null) ({{ __('out of :max', ['max' => $n($column['max'])]) }})@endif@if (! $loop->last) · @endif
    @endforeach
</div>

@if (collect($sheet['rows'])->flatMap(fn ($r) => $r['cells'])->contains(fn ($c) => $c && ! $c['graded'] && ($c['in_total'] ?? true) && ($c['counted'] ?? true) === false))
    <p class="key">{{ __('* Not counted in the total — the board counts the best subjects only.') }}</p>
@endif

@if (collect($sheet['rows'])->flatMap(fn ($r) => $r['cells'])->contains(fn ($c) => $c && ! $c['graded'] && ($c['in_total'] ?? true) === false))
    <p class="key">{{ __('† Marks shown as entered — this subject is not counted in the total, percentage or result.') }}</p>
@endif

<table class="foot" data-pv-section="Summary">
    <tr>
        <td><span class="k">{{ __('Appeared') }}</span><br><span class="v">{{ $sheet['summary']['appeared'] }}</span></td>
        <td><span class="k">{{ __('Passed') }}</span><br><span class="v">{{ $sheet['summary']['passed'] }}</span></td>
        <td><span class="k">{{ __('Compartment') }}</span><br><span class="v">{{ $sheet['summary']['compartment'] }}</span></td>
        <td><span class="k">{{ __('Not passed') }}</span><br><span class="v">{{ $sheet['summary']['failed'] }}</span></td>
        <td><span class="k">{{ __('Pass %') }}</span><br><span class="v">{{ $sheet['summary']['pass_percent'] === null ? '—' : $n($sheet['summary']['pass_percent']) }}</span></td>
        <td><span class="k">{{ __('Highest') }}</span><br><span class="v">{{ $sheet['summary']['highest'] === null ? '—' : $n($sheet['summary']['highest']) }}</span></td>
        <td><span class="k">{{ __('Average') }}</span><br><span class="v">{{ $sheet['summary']['average'] === null ? '—' : $n($sheet['summary']['average']) }}</span></td>
    </tr>
</table>

@if ($sheet['summary']['incomplete'] > 0)
    <p class="key">{{ trans_choice(
        '{1}One student’s result is incomplete — a mark is still missing.|[2,*]:count students’ results are incomplete — marks are still missing.',
        $sheet['summary']['incomplete'],
        ['count' => $sheet['summary']['incomplete']],
    ) }}</p>
@endif

<table class="sign" data-pv-section="Signatures">
    <tr>
        <td>{{ __('Class teacher') }}</td>
        <td>{{ __('Exam controller') }}</td>
        <td>{{ __('Principal') }}</td>
    </tr>
</table>
</body>
</html>
