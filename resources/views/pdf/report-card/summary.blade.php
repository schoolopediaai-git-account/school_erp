{{-- The result in a line of boxes, the ones the design asks for. --}}
@php
    $result = $card['result'];
    $labels = \App\Support\Printing\ReportCardLayout::summaryItemLabels();
@endphp

@if ($block['items'] !== [])
    <table class="summary" style="margin-top: 14px;">
        <tr>
            @foreach ($block['items'] as $item)
                <td>
                    <div class="k">{{ $labels[$item] }}</div>
                    @switch($item)
                        @case('total')
                            <div class="v">{{ $n($result->obtained) }} / {{ $n($result->max) }}</div>
                            @break
                        @case('percent')
                            <div class="v">{{ $result->percent !== null ? $n($result->percent).'%' : '—' }}</div>
                            @break
                        @case('grade')
                            <div class="v">{{ $result->grade ?? '—' }}</div>
                            @break
                        @case('rank')
                            <div class="v">{{ $result->rank ?? '—' }}</div>
                            @break
                        @case('section_rank')
                            <div class="v">{{ $result->section_rank ?? '—' }}</div>
                            @break
                        @case('attendance')
                            <div class="v">{{ $result->attendance_percent !== null ? $n($result->attendance_percent).'%' : '—' }}</div>
                            @break
                        @case('result')
                            <div class="v {{ in_array($result->status, ['FAIL', 'NOT_ELIGIBLE'], true) ? 'fail' : '' }}">{{ $result->statusLabel() }}</div>
                            @break
                    @endswitch
                </td>
            @endforeach
        </tr>
    </table>
@endif
