{{-- One line each for the people who sign, spread across the page: the
     scanned signature above the line if the design has one, the words and
     the name under it. The principal's slot takes the principal's name from
     School details unless the design gives one. --}}
@php
    $slots = $block['slots'];
    $school = $card['school'];
    $count = count($slots);
@endphp

<table class="sign">
    <tr>
        @foreach ($slots as $i => $slot)
            @if ($i > 0)
                <td class="gap" style="width: {{ $count > 2 ? 4 : 10 }}%;"></td>
            @endif
            <td style="border: 0; height: 44px; vertical-align: bottom;">
                @if ($design['signatures'][$i] ?? null)
                    <img src="{{ $design['signatures'][$i] }}" alt="">
                @endif
            </td>
        @endforeach
    </tr>
    <tr>
        @foreach ($slots as $i => $slot)
            @if ($i > 0)
                <td class="gap"></td>
            @endif
            @php
                $name = $slot['name'] !== '' ? $slot['name'] : ($slot['principal'] ? ($school?->principal_name ?? '') : '');
            @endphp
            <td>{{ $slot['label'] }}{{ $name !== '' ? ' — '.$name : '' }}</td>
        @endforeach
    </tr>
</table>
