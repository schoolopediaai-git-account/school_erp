{{--
    The school's name and up to two lines of address, centred down and
    across a box (mm) - a card's heading when no letterhead picture is
    uploaded. dompdf has no vertical centring: the top is worked out from
    the lines' heights.
--}}
@php
    $mmv = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.').'mm';
    $used = 17 * 1.2 * 25.4 / 72 + count($heading['lines']) * 8.5 * 1.35 * 25.4 / 72;
    $pad = max(0, ((float) $height - $used) / 2);
@endphp
<div class="heading" data-heading style="left: {{ $mmv($left) }}; top: {{ $mmv($top + $pad) }}; width: {{ $mmv($width) }}; height: {{ $mmv($height - $pad) }};">
    <b>{{ $heading['name'] }}</b>
    @foreach ($heading['lines'] as $line)
        <span>{{ $line }}</span>
    @endforeach
</div>
