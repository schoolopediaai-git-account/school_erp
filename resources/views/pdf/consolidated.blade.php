{{--
    Consolidated marksheet (M12-05). The year on one line a student: every
    result the school has made this session, side by side - Term 1, Term 2,
    Annual - with the marks, the percentage, the grade and what it came to.

    Read from the stored results, so it agrees with every report card already
    printed.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Consolidated marksheet') }}</title>
    <style>
        @page { margin: 10mm 8mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }
        .title { margin: 2px 0 8px; padding: 5px 0; border-bottom: 1px solid #c9ccd1; text-align: center; font-size: 12px; font-weight: bold; text-transform: uppercase; letter-spacing: .08em; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 3px 4px; }
        .grid th { background: #f1ede8; font-size: 7.5px; text-transform: uppercase; letter-spacing: .03em; }
        .grid th.group { background: #e8e0d6; }
        .grid td.n, .grid th.n { text-align: center; }
        .grid th.repeat { border: 0 !important; background: transparent !important; padding: 0 0 4px !important; font-size: 10px; font-weight: normal; text-transform: none; letter-spacing: 0; text-align: center; }
        .grid th.repeat td, .grid th.repeat th { border: 0 !important; background: transparent !important; height: auto !important; }
        .grid tbody tr:nth-child(even) td { background: #faf8f5; }
        .fail { color: #b3261e; font-weight: bold; }
        .note { margin-top: 8px; font-size: 8px; color: #5f6770; }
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
    $setups = $sheet['setups'];
@endphp

@php
    $heading = view('pdf.partials.letterhead', ['letterhead' => $letterhead, 'aside' => __('Session :s', ['s' => $sheet['session']])])->render()
        .'<div class="title">'.e(__('Consolidated marksheet')).' · '.e($where)
        .($letterhead['image'] ? ' <span style="font-weight: normal; font-size: 9px;">· '.e(__('Session :s', ['s' => $sheet['session']])).'</span>' : '')
        .'</div>';
@endphp

@if ($setups === [])
    {!! $heading !!}
    <p class="note">{{ __('No result has been made for this class yet.') }}</p>
@else
    <table class="grid">
        <thead>
            {{-- The letterhead in the table's head, so it prints again at the top of every page the sheet runs to, as the old ERP's sheets did (owner, 2026-12-06). --}}
            <tr><th class="repeat" colspan="{{ 2 + ($sheet['section'] ? 0 : 1) + 4 * count($setups) }}" data-pv-section="Letterhead">{!! $heading !!}</th></tr>
            <tr>
                <th class="n" rowspan="2" style="width: 24px;">{{ __('Roll') }}</th>
                <th rowspan="2" style="text-align: left;">{{ __('Student') }}</th>
                @if (! $sheet['section'])
                    <th class="n" rowspan="2" style="width: 26px;">{{ __('Sec') }}</th>
                @endif
                @foreach ($setups as $setup)
                    <th class="n group" colspan="4">{{ $setup->name }}</th>
                @endforeach
            </tr>
            <tr>
                @foreach ($setups as $setup)
                    <th class="n">{{ __('Marks') }}</th>
                    <th class="n">%</th>
                    <th class="n">{{ __('Grade') }}</th>
                    <th class="n">{{ __('Result') }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody data-pv-section="Marks">
            @foreach ($sheet['rows'] as $row)
                <tr>
                    <td class="n">{{ $row['roll'] ?? '—' }}</td>
                    <td>{{ $row['student']?->fullName() ?? '—' }}</td>
                    @if (! $sheet['section'])
                        <td class="n">{{ $row['section']?->name ?? '—' }}</td>
                    @endif
                    @foreach ($row['cells'] as $result)
                        @if (! $result)
                            <td class="n">—</td><td class="n">—</td><td class="n">—</td><td class="n">—</td>
                        @else
                            <td class="n">{{ $n($result->obtained) }}/{{ $n($result->max) }}</td>
                            <td class="n">{{ $result->percent === null ? '—' : $n($result->percent) }}</td>
                            <td class="n">{{ $result->grade ?? '—' }}</td>
                            <td class="n @if ($result->status !== \App\Models\Result::PASS) fail @endif">{{ $result->statusLabel() }}</td>
                        @endif
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>

    <p class="note">{{ __('The figures at the foot are for :name, the last result made for this class.', ['name' => $setups[count($setups) - 1]->name]) }}</p>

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
