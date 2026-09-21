{{-- Who the card is for: the fields the design asks for, two to a row, in
     its order - and the photograph beside them if it asks for that. --}}
@php
    $student = $card['student'];
    $result = $card['result'];
    $catalogue = app(\App\Support\Lookups\LookupCatalogue::class);
    $labels = \App\Support\Printing\ReportCardLayout::studentFieldLabels();

    $value = fn (string $field) => match ($field) {
        'name' => $student->fullName(),
        'admission_no' => $student->admission_no,
        'class' => $card['class']->name.($card['section'] ? ' — '.$card['section']->name : ''),
        'roll' => $card['roll'] ?? '—',
        'father' => $student->father?->name ?? '—',
        'mother' => $student->mother?->name ?? '—',
        'dob' => $student->dob?->format('d/m/Y') ?? '—',
        'attendance' => $result->attendance_percent !== null ? $n($result->attendance_percent).'%' : '—',
        'gender' => $catalogue->label($student->gender_id) ?? '—',
        'house' => $card['house'] ?? '—',
        'address' => collect([$student->permanent_address, $student->permanent_city, $catalogue->label($student->permanent_state_id), $student->permanent_pin])->filter()->implode(', ') ?: '—',
        default => '—',
    };

    $pairs = array_chunk($block['fields'], 2);
    $photo = $block['photo'] && $student->photo
        ? \App\Support\Printing\PrintImage::png($student->photo->disk, $student->photo->path, 240)
        : null;
@endphp

@if ($block['title'] !== '')
    <div class="part">{{ $block['title'] }}</div>
@endif

@if ($pairs !== [] || $photo)
    <table class="facts">
        @foreach ($pairs as $i => $pair)
            <tr>
                @foreach ($pair as $field)
                    <td class="k">{{ $labels[$field] }}</td><td class="v">{{ $value($field) }}</td>
                @endforeach
                @if (count($pair) === 1)
                    <td class="k"></td><td class="v"></td>
                @endif
                @if ($photo && $i === 0)
                    <td rowspan="{{ max(1, count($pairs)) }}" style="width: 80px; text-align: right; vertical-align: top;">
                        <img src="{{ $photo }}" style="max-width: 72px; max-height: 90px; border: 1px solid #b9bdc3;" alt="">
                    </td>
                @endif
            </tr>
        @endforeach
    </table>
@endif
