{{--
    All Marksheet (docs/reference/sophia-exam-reports.md §3.5): one part of
    one exam for a section, every subject across - the Marks register grid on
    paper. Blank: the same grid with the marks and attendance left empty, for
    writing by hand. All parts: each subject's parts under its name, with the
    total, in one sheet ($all, $heads).
--}}
@extends('pdf.exam-sheets.layout')

@section('title', __('Marksheet'))

@section('body')
@foreach ($groups as $g => $group)
    <div class="page {{ $g === 0 ? 'first' : '' }}">
        <table class="grid">
            <thead>
                {{-- The letterhead in the table's head, so it prints again at the top of every page the sheet runs to, as the old ERP's sheets did (owner, 2026-12-06). --}}
                <tr><th class="repeat" colspan="{{ 4 + count($columns) }}" data-pv-section="Letterhead">@include('pdf.exam-sheets.heading', ['later' => $g > 0, 'title' => __('Academic Session: :session', ['session' => $session]).' · '.$exam->name.' · '.($all ? __('All parts') : ($part ? $part['title'] : __('Grades'))).' · '.$className.($group['section'] ? ' - '.$group['section']->name : '')])</th></tr>
                @php $rows = $all ? 2 : 1; @endphp
                <tr>
                    <th rowspan="{{ $rows }}" style="width: 52px;">{{ __('Admission Id') }}</th>
                    <th rowspan="{{ $rows }}" style="width: 52px;">{{ __('Class / Section') }}</th>
                    <th rowspan="{{ $rows }}">{{ __('Name') }}</th>
                    <th rowspan="{{ $rows }}" style="width: 50px;">{{ __('Attendance') }}</th>
                    @if ($all)
                        @foreach ($heads as $head)
                            <th colspan="{{ $head['span'] }}">{{ $head['label'] }}</th>
                        @endforeach
                    @else
                        @foreach ($columns as $column)
                            <th>{{ $column['head'] }}</th>
                        @endforeach
                    @endif
                </tr>
                @if ($all)
                    <tr>
                        @foreach ($columns as $column)
                            <th>{{ $column['head'] }}</th>
                        @endforeach
                    </tr>
                @endif
            </thead>
            <tbody data-pv-section="Marks">
                @foreach ($group['pages'] as $page)
                    @foreach ($page as $st)
                        <tr>
                            <td class="n">{{ $st['admission_no'] }}</td>
                            <td class="n">{{ $st['class'] }}</td>
                            <td class="lead" style="height: {{ $blank ? '18px' : 'auto' }};">{{ $st['name'] }}</td>
                            <td class="n">{{ $st['attendance'] }}</td>
                            @foreach ($st['cells'] as $i => $cell)
                                <td class="n" style="{{ $st['takes'][$i] ? '' : 'background: #e9e6e1;' }}{{ ($columns[$i]['col'] ?? null) === 'total' ? ' font-weight: bold;' : '' }}">{{ $cell }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>

        <div class="key">
            {{ __('A shaded box: the student does not take that subject.') }}
            @unless ($blank)
                {{ __('AB: absent. A blank box: a mark is still to be entered.') }}
            @endunless
        </div>
    </div>
@endforeach
@endsection
