{{--
    A report card from the school's own layout (ReportLayoutPrinter): a page
    of paper per layout page per student, the uploaded picture underneath
    when it is printed, and every value absolutely placed in mm from the
    page's top left. `guides` outlines every box with its name - a test print
    for lining the values up with the school's paper.
--}}
@php
    [$pw, $ph] = $paper;
    $mm = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.').'mm';
    $total = 0;
    foreach ($cards as $card) { $total += count($card['pages']); }
    $n = 0;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ __('Report card') }}</title>
    <style>
        @page { margin: 0; }
        * { margin: 0; padding: 0; }
        /* The family the card's own printed labels use (one font on the card). */
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; color: #000; font-variant-numeric: tabular-nums; }
        /* A hair short of the paper, so rounding never spills onto an empty page.
           No overflow: hidden here - dompdf then drops absolutely placed images. */
        .page { position: relative; width: {{ $mm($pw) }}; height: {{ $mm($ph - 0.4) }}; page-break-after: always; }
        .page.last { page-break-after: auto; }
        .bg { position: absolute; left: 0; top: 0; width: {{ $mm($pw) }}; height: {{ $mm($ph) }}; }
        .f { position: absolute; overflow: hidden; }
        .one { white-space: nowrap; }
        .wrap { white-space: normal; line-height: 1.25; }
        /* A table cell: one line, cut at its edge; a header a little smaller. */
        .c { position: absolute; overflow: hidden; white-space: nowrap; }
        .c.g { border-bottom: 0.1mm dotted #d0021b; }
        .photo { position: absolute; }
        /* The school's name and address where no letterhead picture is uploaded. */
        .heading { position: absolute; text-align: center; overflow: hidden; }
        .heading b { display: block; font-family: 'Poppins', 'Noto Sans', sans-serif; font-weight: bold; font-size: 17pt; line-height: 1.2; letter-spacing: 0.3pt; }
        .heading span { display: block; font-size: 8.5pt; line-height: 1.35; color: #444; }
        .guide { position: absolute; border: 0.25mm dashed #d0021b; }
        /* The name just above its box, so the value inside stays readable. */
        .guide span { position: absolute; left: -0.25mm; top: -2.4mm; font-size: 5pt; font-weight: bold; line-height: 1.1; color: #d0021b; background: #fff; padding: 0 0.5mm; white-space: nowrap; }
    </style>
</head>
<body>
@foreach ($cards as $card)
    @foreach ($card['pages'] as $page)
        @php $n++; @endphp
        <div class="page{{ $n === $total ? ' last' : '' }}">
            @if ($page['background'])
                <img class="bg" src="{{ $page['background'] }}" alt="">
            @endif

            @if (! empty($page['letterhead']))
                {{-- The school's letterhead in the room the layout keeps at the top (ReportLayoutPrinter::letterhead). --}}
                @php $lh = $page['letterhead']; @endphp
                <img class="photo" data-letterhead src="{{ $lh['src'] }}" alt="" style="left: {{ $mm($lh['left']) }}; top: {{ $mm($lh['top']) }}; width: {{ $mm($lh['width']) }}; height: {{ $mm($lh['height']) }};">
            @endif
            @if (! empty($page['heading']))
                @include('pdf.report-layout.heading', ['heading' => $page['heading'], 'left' => 10, 'top' => 4, 'width' => $pw - 20, 'height' => ($letterheadRoom ?? 0) - 6])
            @endif
            @if ($guides && ($letterheadRoom ?? 0) > 0 && $loop->first)
                <div class="guide pv-screen-only" style="left: 0; top: 0; width: {{ $mm($pw - 0.5) }}; height: {{ $mm($letterheadRoom) }};"><span style="top: 0.5mm; left: 0.5mm;">{{ __('Space for the letterhead') }}</span></div>
            @endif

            @foreach ($page['items'] as $item)
                @php
                    $f = $item['field'];
                    $box = 'left: '.$mm($f['x']).'; top: '.$mm($f['y']).'; width: '.$mm($f['w']).'; height: '.$mm($f['h']).';';
                    // Text keeps 0.8 mm off the box's sides, as a table cell does.
                    $inset = 'left: '.$mm($f['x'] + 0.8).'; top: '.$mm($f['y']).'; width: '.$mm($f['w'] - 1.6).'; height: '.$mm($f['h']).';';
                    // One line shrinks to fit its box (ReportLayoutPrinter::fit); a remark wraps instead.
                    $size = $item['kind'] === 'text' && ! $item['wrap'] ? $fit((string) $item['text'], $f['w'] - 1.6, (float) $f['size'], (bool) $f['bold']) : $f['size'];
                    $font = 'font-size: '.$size.'pt; font-weight: '.($f['bold'] ? 'bold' : 'normal').'; text-align: '.$f['align'].';';
                    // One line centred down its box by hand: dompdf sets a TTF font's text at the foot
                    // of a tall line box, so the line is one em high and the box padded above it.
                    $drop = max(0, ($f['h'] - $size * 25.4 / 72) / 2 - 0.6);
                    if ($item['kind'] === 'text' && ! $item['wrap']) {
                        $inset = 'left: '.$mm($f['x'] + 0.8).'; top: '.$mm($f['y'] + $drop).'; width: '.$mm($f['w'] - 1.6).'; height: '.$mm($f['h'] - $drop).';';
                    }
                @endphp

                @if ($item['kind'] === 'text' && $item['text'] !== null && $item['text'] !== '')
                    <div class="f {{ $item['wrap'] ? 'wrap' : 'one' }}" data-key="{{ $f['key'] }}" style="{{ $inset }} {{ $font }}{{ $item['wrap'] ? '' : ' line-height: 1;' }}">{{ $item['text'] }}</div>
                @elseif ($item['kind'] === 'image' && $item['image'])
                    {{-- Placed on the page itself: dompdf loses an image inside a clipped box. --}}
                    <img class="photo" data-key="{{ $f['key'] }}" src="{{ $item['image']['src'] }}" alt="" style="left: {{ $mm($f['x'] + $item['image']['left']) }}; top: {{ $mm($f['y'] + $item['image']['top']) }}; width: {{ $mm($item['image']['width']) }}; height: {{ $mm($item['image']['height']) }};">
                @elseif ($item['kind'] === 'heading' && ! empty($item['heading']))
                    @include('pdf.report-layout.heading', ['heading' => $item['heading'], 'left' => $f['x'], 'top' => $f['y'], 'width' => $f['w'], 'height' => $f['h']])
                @elseif ($item['kind'] === 'table' && $item['table'])
                    @php
                        // A grid of placed cells, not an HTML table: dompdf ignores
                        // column widths and is slow at table layout. Rows that do
                        // not fit in the box are not printed.
                        $t = $item['table'];
                        $rh = (float) $t['row_height'];
                        $lines = $t['header'] ? array_merge([$t['header']], $t['rows']) : $t['rows'];
                        $lines = array_slice($lines, 0, max(0, (int) floor(($f['h'] + 0.01) / $rh)));
                        $lefts = [];
                        $at = (float) $f['x'];
                        foreach ($t['widths'] as $i => $pct) {
                            $lefts[$i] = [$at, $f['w'] * $pct / 100];
                            $at += $f['w'] * $pct / 100;
                        }
                    @endphp
                    @foreach ($lines as $r => $line)
                        @php $head = $t['header'] && $r === 0; @endphp
                        @foreach ($line as $i => $cell)
                            @php
                                $cellFit = $head
                                    ? $fitHeader((string) $cell, $lefts[$i][1] - 1.6, round($f['size'] * 0.85, 1), (bool) $f['bold'], $rh)
                                    : ['size' => $fit((string) $cell, $lefts[$i][1] - 1.6, (float) $f['size'], (bool) $f['bold']), 'lines' => 1];
                                $cellSize = $cellFit['size'];
                                // Two lines of a header, centred in the row by hand (dompdf has no vertical centring of a block).
                                // One line: an em-high line centred by padding, as for a value above.
                                $pad = $cellFit['lines'] === 2 ? max(0, ($rh - 2 * $cellSize * 1.1 * 25.4 / 72) / 2) : max(0, ($rh - $cellSize * 25.4 / 72) / 2 - 0.6);
                                $lineHeight = $cellFit['lines'] === 2 ? round($cellSize * 1.1, 2).'pt; white-space: normal' : '1';
                            @endphp
                            <div class="c{{ $guides ? ' g pv-screen-line' : '' }}" data-key="{{ $f['key'] }}" style="left: {{ $mm($lefts[$i][0] + 0.8) }}; top: {{ $mm($f['y'] + $r * $rh + $pad) }}; width: {{ $mm($lefts[$i][1] - 1.6) }}; height: {{ $mm($rh - $pad) }}; line-height: {{ $lineHeight }}; font-size: {{ $cellSize }}pt; font-weight: {{ $f['bold'] ? 'bold' : 'normal' }}; text-align: {{ $t['aligns'][$i] }};">{{ $cell }}</div>
                        @endforeach
                    @endforeach
                @endif

                @if ($guides)
                    <div class="guide pv-screen-only" style="{{ $box }}"><span>{{ $item['label'] }}{{ $f['exam'] ? ' · '.__('exam :n', ['n' => $f['exam']]) : '' }}</span></div>
                @endif
            @endforeach
        </div>
    @endforeach
@endforeach
</body>
</html>
