{{--
    The old ERP's year toolsheets (TS Subject / Grade 1-8), its Class 9
    subject-wise sheet and its Students Tabulation Report
    (ExamPrintSheetService): a page a worksheet - the letterhead in place of
    the old banner, the session, the sheet's own lines, the grid, and under a
    blank sheet the old totals and signature lines.
    $title, $worksheets, $letterhead, $kind.
--}}
@extends('pdf.exam-sheets.layout')

@section('title', $title)

@section('body')
<style>
    .titles { text-align: center; margin: 0 0 6px; }
    .titles div { font-size: 11px; font-weight: bold; padding: 1px 0; }
    .titles div.first { font-size: 12px; }
    .grid th { font-size: 9px; }
    .grid td { height: 20px; font-size: 9.5px; }
    .grid td.c { text-align: center; font-weight: bold; }
    .grid td.weak { text-align: left; font-weight: normal; }
    .foot { width: 100%; margin-top: 26px; }
    .foot td { border: 0; padding: 10px 4px; font-size: 10px; font-weight: bold; white-space: nowrap; }
    .summary { margin-top: 12px; width: 100%; }
    .summary th, .summary td { border: 1px solid #6b7178; padding: 3px 5px; font-size: 9px; }
    .summary th { background: #f1ede8; }
    .bar { background: #e07a7a; height: 9px; }
    /* Framed (old "CON. TOOLSHEET 9-10 (FILLED)"): the title lines and the
       signature lines are rows of the sheet, all inside one thick frame. */
    .framed .edge-l { border-left: 2px solid #000 !important; }
    .framed .edge-r { border-right: 2px solid #000 !important; }
    .framed .edge-t { border-top: 2px solid #000 !important; }
    .framed .edge-b { border-bottom: 2px solid #000 !important; }
    .framed th.title-row { background: #fff; font-size: 11px; padding: 4px; }
    .framed th.title-row.first { font-size: 12px; }
    .framed td.foot-row { padding: 0; }
    /* Monthly sheets: room to write by hand. */
    .grid.tall td { height: 30px; }
    .framed .inner { width: 100%; }
    .framed .inner td { border: 0 !important; padding: 14px 6px 6px; font-size: 10px; font-weight: bold; white-space: nowrap; height: auto; }
</style>

@foreach ($worksheets as $w => $ws)
    @php
        // A toolsheet (ToolsheetExportService) has plain headings only.
        $ws += ['columns' => [], 'groups' => [], 'footer' => [], 'notes' => []];
        $fixed = count($ws['headings']) - count($ws['columns']) - ($kind === 'tabulation' ? 1 : 0);
        $framed = in_array($kind, ['filled-pt', 'academic', 'activity'], true);
        // The column the name is in: bold and left aligned.
        $nameCol = match ($kind) { 'tabulation' => 3, 'academic', 'activity' => 1, default => 2 };
        $lastRow = count($ws['rows']) - 1;
        // No signature rows under it: the frame closes on the last student.
        $closeOnRow = $framed && $ws['footer'] === [];
        // A hand-filled sheet sets its column widths from the sheet's own, so
        // every box is wide enough to write in (one column a group there).
        $sum = array_sum($ws['widths'] ?? []) ?: 1;
        $width = fn (int $i) => ! empty($ws['tall']) && isset($ws['widths'][$i]) ? 'width: '.round($ws['widths'][$i] / $sum * 100, 2).'%;' : '';
        $span = $ws['groups'] !== [] ? $fixed + count($ws['columns']) : count($ws['headings']);
    @endphp
    <div class="page {{ $w === 0 ? 'first' : '' }}">
        <table class="grid {{ $framed ? 'framed' : '' }} {{ ! empty($ws['tall']) ? 'tall' : '' }}">

            <thead>
                {{-- The letterhead in the table's head, so it prints again at the top of every page the sheet runs to, as the old ERP's sheets did (owner, 2026-12-06). --}}
                <tr><th class="repeat" colspan="{{ $span }}" data-pv-section="Letterhead">
                    <div class="{{ $w > 0 ? 'pv-print-only' : '' }}">@include('pdf.partials.letterhead', ['letterhead' => $letterhead, 'pageWidth' => $kind === 'theory-practical' ? 190 : 277])</div>
                    @unless ($framed)
                        <div class="titles">
                            @foreach ($ws['titles'] as $t => $line)
                                {{-- The old sheet set its title parts well apart. --}}
                                <div class="{{ $t === 0 ? 'first' : '' }}">{!! str_replace('    ', str_repeat('&nbsp;', 8), e($line)) !!}</div>
                            @endforeach
                        </div>
                    @endunless
                </th></tr>
                @if ($framed)
                    @foreach ($ws['titles'] as $t => $line)
                        <tr><th colspan="{{ $span }}" class="title-row edge-l edge-r {{ $t === 0 ? 'first edge-t' : '' }}">{!! str_replace('    ', str_repeat('&nbsp;', 8), e($line)) !!}</th></tr>
                    @endforeach
                @endif
                @if ($ws['groups'] !== [])
                    {{-- The exam over its parts, as the old sheet's two heading rows. --}}
                    <tr>
                        @foreach (array_slice($ws['headings'], 0, $fixed) as $h => $head)
                            <th rowspan="2" class="{{ $h === 0 ? 'edge-l' : '' }}" style="{{ $width($h) }}">{{ $head }}</th>
                        @endforeach
                        @foreach ($ws['groups'] as $g => $group)
                            <th colspan="{{ $group['span'] }}" class="{{ $g === count($ws['groups']) - 1 ? 'edge-r' : '' }}" style="{{ $group['span'] === 1 ? $width($fixed + $g) : '' }}">{{ $group['label'] }}</th>
                        @endforeach
                    </tr>
                    <tr>
                        @foreach ($ws['columns'] as $k => $column)
                            <th class="{{ $k === count($ws['columns']) - 1 ? 'edge-r' : '' }}">{{ $column }}</th>
                        @endforeach
                    </tr>
                @else
                    <tr>
                        @foreach ($ws['headings'] as $h => $head)
                            <th class="{{ $h === 0 ? 'edge-l' : '' }} {{ $h === count($ws['headings']) - 1 ? 'edge-r' : '' }}">{{ $head }}</th>
                        @endforeach
                    </tr>
                @endif
            </thead>
            <tbody data-pv-section="Marks">
                @foreach ($ws['rows'] as $r => $row)
                    <tr>
                        @foreach ($row as $c => $cell)
                            @php $edge = ($c === 0 ? ' edge-l' : '').($c === count($row) - 1 ? ' edge-r' : '').($closeOnRow && $r === $lastRow ? ' edge-b' : ''); @endphp
                            @if ($kind === 'tabulation' && $c === count($row) - 1)
                                <td class="weak{{ $edge }}">{{ $cell }}</td>
                            @elseif ($c === $nameCol)
                                <td class="lead{{ $edge }}">{{ $cell }}</td>
                            @else
                                <td class="c{{ $edge }}">{{ $cell }}</td>
                            @endif
                        @endforeach
                    </tr>
                @endforeach
                @if ($framed)
                    {{-- The old sheet's totals and signatures, inside the frame. --}}
                    @foreach ($ws['footer'] as $l => $line)
                        <tr><td colspan="{{ $span }}" class="foot-row edge-l edge-r {{ $l === count($ws['footer']) - 1 ? 'edge-b' : '' }}" data-pv-section="Signatures">
                            <table class="inner"><tr>
                                @foreach ($line as $label)
                                    <td>{{ __($label) }} : ______________________</td>
                                @endforeach
                            </tr></table>
                        </td></tr>
                    @endforeach
                @endif
            </tbody>
        </table>

        @if ($ws['footer'] !== [] && ! $framed)
            <table class="foot" data-pv-section="Signatures">
                @foreach ($ws['footer'] as $line)
                    <tr>
                        @foreach ($line as $label)
                            <td>{{ __($label) }} : ______________________</td>
                        @endforeach
                    </tr>
                @endforeach
            </table>
        @endif

        @if ($kind === 'toolsheet' && $ws['notes'] !== [])
            @foreach ($ws['notes'] as $note)
                <div class="key">{{ $note }}</div>
            @endforeach
        @endif

        @if ($kind === 'tabulation')
            <div class="key">{{ $ws['notes'][0] ?? '' }}</div>

            @if (($ws['summary'] ?? []) !== [])
                @php $top = max(array_column($ws['summary'], 'average')) ?: 1; @endphp
                <div style="margin-top: 10px; font-size: 11px; font-weight: bold;">{{ __('Subject Wise Weak Marks') }}</div>
                <table class="summary" data-pv-section="Weak marks summary">
                    <thead>
                        <tr>
                            <th style="width: 18%;">{{ __('Subject') }}</th>
                            <th style="width: 8%;">{{ __('Students') }}</th>
                            <th style="width: 10%;">{{ __('Average weak marks') }}</th>
                            <th style="width: 18%;"></th>
                            <th>{{ __('Who') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ws['summary'] as $s)
                            <tr>
                                <td><strong>{{ $s['subject'] }}</strong></td>
                                <td style="text-align: center;">{{ $s['students'] }}</td>
                                <td style="text-align: center;">{{ \App\Services\ExamSheetService::number($s['average']) }}</td>
                                <td><div class="bar" style="width: {{ max(4, round($s['average'] / $top * 100)) }}%;"></div></td>
                                <td>{{ $s['who'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endif
    </div>
@endforeach
@endsection
