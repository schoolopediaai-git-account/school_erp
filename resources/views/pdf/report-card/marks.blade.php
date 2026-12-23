{{-- Marked subjects, a table for each report card part, with the columns the
     design asks for. The total of the exams only means something when there
     is more than one exam, so it is left out when there is one. --}}
@php
    $exams = $card['exams'];
    $cols = $block['columns'];
    $showExams = in_array('exams', $cols, true);
    $showTotal = in_array('total', $cols, true) && count($exams) > 1;
    $outOf = fn ($obtained, $max) => $n($obtained).($block['out_of'] ? '<span class="muted">/'.e($n($max)).'</span>' : '');
@endphp

@foreach ($card['marked'] as $group)
    <div class="part">{{ $block['title'] !== '' ? $block['title'].($loop->count > 1 ? ' — '.$group['part'] : '') : $group['part'] }}</div>
    <table class="grid">
        <thead>
            <tr>
                <th style="text-align: left;">{{ __('Subject') }}</th>
                @if ($showExams)
                    @foreach ($exams as $exam)
                        <th class="n">{{ $exam['name'] }}</th>
                    @endforeach
                @endif
                @if ($showTotal)
                    <th class="n">{{ __('Total') }}</th>
                @endif
                @if (in_array('grade', $cols, true))
                    <th class="n">{{ __('Grade') }}</th>
                @endif
                @if (in_array('result', $cols, true))
                    <th class="n">{{ __('Result') }}</th>
                @endif
                @if (in_array('remark', $cols, true))
                    <th style="text-align: left;">{{ __('Remark') }}</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($group['subjects'] as $s)
                <tr>
                    {{-- Best of N: a subject left out of the total is starred.
                         A marks-or-grade subject never counts: it gets its own mark. --}}
                    <td>{{ $s['name'] }}@if (($s['in_total'] ?? true) === false) †@elseif (($s['counted'] ?? true) === false) *@endif</td>
                    @if ($showExams)
                        @foreach ($exams as $exam)
                            @php $e = $s['exams'][$exam['id']] ?? null; @endphp
                            <td class="n">
                                @if (! $e) —
                                @elseif ($e['absent']) {{ __('AB') }}
                                @else {!! $outOf($e['obtained'], $e['max']) !!}
                                @endif
                            </td>
                        @endforeach
                    @endif
                    @if ($showTotal)
                        <td class="n">{!! $outOf($s['obtained'], $s['max']) !!}</td>
                    @endif
                    @if (in_array('grade', $cols, true))
                        <td class="n {{ $s['passed'] === false ? 'fail' : '' }}">{{ $s['grade'] ?? ($s['passed'] === false ? __('Not passed') : '—') }}</td>
                    @endif
                    @if (in_array('result', $cols, true))
                        <td class="n {{ $s['passed'] === false ? 'fail' : '' }}">{{ match ($s['passed']) { true => __('Passed'), false => __('Not passed'), default => '—' } }}</td>
                    @endif
                    @if (in_array('remark', $cols, true))
                        <td>{{ $s['remark'] ?? '' }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
@endforeach

@if (collect($card['marked'])->flatMap(fn ($g) => $g['subjects'])->contains(fn ($s) => ($s['in_total'] ?? true) && ($s['counted'] ?? true) === false))
    <p class="muted" style="margin-top: 4px; font-size: 8px;">{{ __('* Not counted in the total and percentage — the board counts the best subjects only.') }}</p>
@endif

@if (collect($card['marked'])->flatMap(fn ($g) => $g['subjects'])->contains(fn ($s) => ($s['in_total'] ?? true) === false))
    <p class="muted" style="margin-top: 4px; font-size: 8px;">{{ __('† Marks shown as entered — not counted in the total, percentage or result.') }}</p>
@endif
