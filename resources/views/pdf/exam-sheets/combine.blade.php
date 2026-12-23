{{--
    Combine 11-12 (docs/reference/sophia-exam-reports.md §3.6): the chosen
    exams side by side per student - Theory and Practical/IA rows each, their
    sums, then grand total, percentage, division and rank. Two a page.
--}}
@extends('pdf.exam-sheets.layout')

@section('title', __('Consolidated sheet'))

@section('body')
@php $width = count($columns) + 2; @endphp
@foreach ($groups as $g => $group)
    @foreach ($group['pages'] as $p => $page)
        <div class="page {{ $g === 0 && $p === 0 ? 'first' : '' }}">
            @include('pdf.exam-sheets.heading', ['later' => $g > 0 || $p > 0])

            <table class="grid">
                <tr>
                    <th class="lead" colspan="2">{{ $className }}@if ($group['section']) - {{ $group['section']->name }}@endif</th>
                    @foreach ($columns as $column)
                        <th>{{ $column['name'] }}</th>
                    @endforeach
                </tr>

                @foreach ($page as $st)
                    <tr>
                        <td colspan="{{ $width }}">
                            <table class="who" data-pv-section="Student details">
                                <tr>
                                    <td class="photo">@if ($st['photo'])<img src="{{ $st['photo'] }}" alt="">@endif</td>
                                    <td><span class="k">{{ __('Roll No.') }} :</span> {{ $st['roll'] }}<br><span class="k">{{ __('Reg. No.') }} :</span> {{ $st['admission_no'] }}</td>
                                    <td><span class="k">{{ __('Student Name') }} :</span> {{ $st['name'] }} @if ($st['left'])<span class="tag">{{ __('LEFT') }}</span>@endif<br><span class="k">{{ __('DOB') }} :</span> {{ $st['dob'] }}</td>
                                    <td><span class="k">{{ __('Father\'s Name') }} :</span> {{ $st['father'] }}<br><span class="k">{{ __('Mother\'s Name') }} :</span> {{ $st['mother'] }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    @foreach ($st['exam_rows'] as $examRow)
                        @foreach ($examRow['lines'] as $l => $line)
                            <tr data-pv-section="Marks">
                                @if ($l === 0)
                                    <td class="lead" rowspan="{{ count($examRow['lines']) }}">{{ $examRow['exam'] }}</td>
                                @endif
                                <td class="lead">{{ $line['label'] }}</td>
                                @foreach ($line['cells'] as $cell)
                                    <td class="n">{{ $cell }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    @endforeach

                    <tr data-pv-section="Marks">
                        <td class="lead">{{ __('Total') }}</td>
                        <td class="lead">{{ __('Theory Practical/IA') }}</td>
                        @foreach ($st['totals'] as $cell)
                            <td class="n">{{ $cell }}</td>
                        @endforeach
                    </tr>
                    <tr>
                        <td colspan="{{ $width }}">
                            <table class="facts" data-pv-section="Result">
                                <tr>
                                    <td><span class="k">{{ __('Attendance') }} :</span> {{ $st['attendance'] }}</td>
                                    <td><span class="k">{{ __('Grand Total') }}:</span> {{ $st['grand'] }}</td>
                                    <td><span class="k">{{ __('Percentage') }}:</span> {{ $st['percent'] }}</td>
                                    <td><span class="k">{{ __('Division') }}:</span> {{ $st['division'] }}</td>
                                    <td><span class="k">{{ __('Rank') }}:</span> {{ $st['rank'] }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="{{ $width }}">
                            <table class="facts" data-pv-section="Result">
                                <tr>
                                    <td style="width: 25%;"><span class="k">{{ __('Promoted To') }} :</span> {{ $st['promoted_to'] }}</td>
                                    <td style="width: 75%;"><span class="k">{{ __('Remarks') }} :</span> {{ $st['remark'] }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    @unless ($loop->last)
                        <tr class="gap"><td colspan="{{ $width }}"></td></tr>
                    @endunless
                @endforeach
            </table>

            <div class="key">
                {{ __('-- in Percentage, Division and Rank: absent (AB), below the theory pass mark, or a mark still to be entered. AB counts as 0 in the totals.') }}
                @if ($ranked > 0)
                    {{ trans_choice('{1}Only the top student on this sheet gets a rank.|[2,*]Only the top :count on this sheet get a rank.', $ranked, ['count' => $ranked]) }}
                @endif
            </div>
        </div>
    @endforeach
@endforeach
@endsection
