{{--
    CON. All Class (docs/reference/sophia-exam-reports.md §3.2): one exam of a
    class, a block a student, `per_page` students a page. Every figure is
    the engine's; ExamSheetController has already laid them out as rows.
--}}
@extends('pdf.exam-sheets.layout')

@section('title', __('Consolidated sheet'))

@section('body')
@php $width = count($columns) + 1; @endphp
@foreach ($groups as $g => $group)
    @foreach ($group['pages'] as $p => $page)
        <div class="page {{ $g === 0 && $p === 0 ? 'first' : '' }}">
            @include('pdf.exam-sheets.heading', ['later' => $g > 0 || $p > 0])

            <table class="grid">
                <tr>
                    <th class="lead">{{ $exam->name }} - {{ $className }}@if ($group['section']) - {{ $group['section']->name }}@endif</th>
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
                                    <td class="half"><span class="k">{{ __('Roll No.') }} :</span> {{ $st['roll'] }}<br><span class="k">{{ __('Student Name') }} :</span> {{ $st['name'] }} @if ($st['left'])<span class="tag">{{ __('LEFT') }}</span>@endif</td>
                                    <td><span class="k">{{ __('Father Name') }} :</span> {{ $st['father'] }}<br><span class="k">{{ __('Mother Name') }} :</span> {{ $st['mother'] }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    @unless ($senior)
                        <tr>
                            <td colspan="{{ $width }}">
                                <table class="facts" data-pv-section="Student details">
                                    <tr>
                                        <td><span class="k">{{ __('Reg. No.') }} :</span> {{ $st['admission_no'] }}</td>
                                        <td><span class="k">{{ __('Attendance') }} :</span> {{ $st['attendance'] }}</td>
                                        <td><span class="k">{{ __('DOB') }} :</span> {{ $st['dob'] }}</td>
                                        <td><span class="k">{{ __('Aadhar No.') }} :</span> {{ $st['aadhaar'] }}</td>
                                        <td><span class="k">{{ __('PEN No.') }} :</span> {{ $st['pen'] }}</td>
                                    </tr>
                                    <tr>
                                        <td><span class="k">{{ __('Height') }} :</span> {{ $st['height'] }}</td>
                                        <td><span class="k">{{ __('Weight') }} :</span> {{ $st['weight'] }}</td>
                                        <td><span class="k">{{ __('Blood Group') }} :</span> {{ $st['blood_group'] }}</td>
                                        <td><span class="k">{{ __('Promoted To') }} :</span> {{ $st['promoted_to'] }}</td>
                                        <td><span class="k">{{ __('Remarks') }} :</span> {{ $st['remark'] }}</td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    @endunless

                    @foreach ($st['lines'] as $line)
                        <tr data-pv-section="Marks">
                            <td class="lead">{{ $line['label'] }}</td>
                            @foreach ($line['cells'] as $cell)
                                <td class="n">{{ $cell }}</td>
                            @endforeach
                        </tr>
                    @endforeach

                    {{-- Life Skills, Attitudes & Values, the I-II domains: a
                         heading row of subject names and a Grade row, as many
                         rows as the columns need. --}}
                    @foreach ($st['blocks'] as $block)
                        @foreach (array_chunk(array_keys($block['names']), max(1, count($columns))) as $c => $chunk)
                            <tr>
                                <th class="lead">{{ $c === 0 ? $block['label'] : '' }}</th>
                                @foreach ($chunk as $i)
                                    <th>{{ $block['names'][$i] }}</th>
                                @endforeach
                                @if (count($chunk) < count($columns))
                                    <td colspan="{{ count($columns) - count($chunk) }}" rowspan="2"></td>
                                @endif
                            </tr>
                            <tr data-pv-section="Marks">
                                <td class="lead">{{ __('Grade') }}</td>
                                @foreach ($chunk as $i)
                                    <td class="n">{{ $block['grades'][$i] }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    @endforeach

                    @if ($senior)
                        <tr>
                            <td colspan="{{ $width }}">
                                <table class="facts" data-pv-section="Student details">
                                    <tr>
                                        <td><span class="k">{{ __('Reg. No.') }} :</span> {{ $st['admission_no'] }}</td>
                                        <td><span class="k">{{ __('Attendance') }} :</span> {{ $st['attendance'] }}</td>
                                        <td><span class="k">{{ __('DOB') }} :</span> {{ $st['dob'] }}</td>
                                        <td><span class="k">{{ __('Promoted To') }} :</span> {{ $st['promoted_to'] }}</td>
                                        <td><span class="k">{{ __('Remarks') }} :</span> {{ $st['remark'] }}</td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    @endif

                    @unless ($loop->last)
                        <tr class="gap"><td colspan="{{ $width }}"></td></tr>
                    @endunless
                @endforeach
            </table>

            <div class="key">
                {{ __('-- : absent (AB) in a part, so the subject has no total or grade.') }}
                {{ __('A blank total: a mark is still to be entered.') }}
            </div>
        </div>
    @endforeach
@endforeach
@endsection
