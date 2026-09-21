{{-- Graded subjects: the grade and what it means. --}}
@foreach ($card['graded'] as $group)
    <div class="part">{{ $block['title'] !== '' ? $block['title'].($loop->count > 1 ? ' — '.$group['part'] : '') : $group['part'] }}</div>
    <table class="grid">
        <thead>
            <tr>
                <th style="text-align: left;">{{ __('Area') }}</th>
                @if (in_array('grade', $block['columns'], true))
                    <th class="n">{{ __('Grade') }}</th>
                @endif
                @if (in_array('remark', $block['columns'], true))
                    <th style="text-align: left;">{{ __('Remark') }}</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($group['subjects'] as $s)
                <tr>
                    <td>{{ $s['name'] }}</td>
                    @if (in_array('grade', $block['columns'], true))
                        <td class="n">{{ $s['absent'] ? __('AB') : ($s['grade'] ?? '—') }}</td>
                    @endif
                    @if (in_array('remark', $block['columns'], true))
                        <td>{{ $s['remark'] }}</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
@endforeach
