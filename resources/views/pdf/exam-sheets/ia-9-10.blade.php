{{--
    CON. 9-10 (docs/reference/sophia-exam-reports.md §3.3): a line a student;
    per subject the IA beside the main paper (or T and P for a subject marked
    Theory / Practical). The main paper is headed with its real title, not the
    old sheet's fixed "PRE BOARD".
--}}
@extends('pdf.exam-sheets.layout')

@section('title', __('Consolidated sheet'))

@section('body')
@foreach ($groups as $g => $group)
    <div class="page {{ $g === 0 ? 'first' : '' }}">
        @include('pdf.exam-sheets.heading', ['title' => '', 'later' => $g > 0])

        <table class="grid">
            <thead>
                <tr>
                    <th class="lead">{{ $exam->name }}</th>
                    <th class="lead">{{ __('Class') }} : {{ $className }}</th>
                    <th class="lead">{{ __('Section') }} : {{ $group['section']?->name }}</th>
                    <th colspan="{{ count($columns) * 2 }}">{{ __('Consolidated Sheet for Session :session', ['session' => $session]) }}</th>
                </tr>
                <tr>
                    <th rowspan="3" style="width: 34px;">{{ __('Roll No.') }}</th>
                    <th rowspan="3" style="width: 56px;">{{ __('Admission Id') }}</th>
                    <th rowspan="3">{{ __('Name') }}</th>
                    <th colspan="{{ count($columns) * 2 }}">{{ __('Subjects') }}</th>
                </tr>
                <tr>
                    @foreach ($columns as $column)
                        <th colspan="2">{{ $column['name'] }}</th>
                    @endforeach
                </tr>
                <tr>
                    @foreach ($columns as $column)
                        <th>{{ $column['heads'][0] }}</th>
                        <th>{{ $column['heads'][1] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody data-pv-section="Marks">
                @foreach ($group['pages'] as $page)
                    @foreach ($page as $st)
                        <tr>
                            <td class="n">{{ $st['roll'] }}</td>
                            <td class="n">{{ $st['admission_no'] }}</td>
                            <td class="lead">{{ $st['name'] }}</td>
                            @foreach ($st['cells'] as [$first, $second])
                                <td class="n">{{ $first }}</td>
                                <td class="n">{{ $second }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                @endforeach
            </tbody>
        </table>

        <div class="key">
            {{ __('IA: the parts other than the written paper, added and rounded half up once at the end. AB: absent. A blank: a mark is still to be entered.') }}
        </div>
    </div>
@endforeach
@endsection
