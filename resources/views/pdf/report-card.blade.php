{{--
    Report card (M12-04, M12-06). Read by the PDF renderer, not a browser:
    plain tables, inline CSS, one card a page. Everything printed comes from
    the stored result, so a card printed next year matches this one.

    What is printed, in what order, is the design's ($design, from
    ReportCardTemplateService): each block that is switched on is one partial
    in pdf/report-card/. A result with no design prints the built-in one -
    the card as it was before designs existed.
--}}
@php
    $design ??= app(\App\Services\ReportCardTemplateService::class)->design(null);
    $look = $design['settings'];
    $accent = $look['accent'];
    $size = \App\Support\Printing\ReportCardLayout::FONTS[$look['font']] ?? 10;
    $n = fn ($v) => $v === null ? '—' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Report card') }}</title>
    <style>
        @page { margin: 14mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: {{ $size }}px; color: #1f2328; }
        .card { page-break-after: always; position: relative; }
        .card:last-child { page-break-after: auto; }
        table { width: 100%; border-collapse: collapse; }
        .muted { color: #5f6770; }
        .title { margin: 4px 0 8px; padding: 6px 0; border-bottom: 1px solid #c9ccd1; text-align: center; font-size: {{ $size + 3 }}px; font-weight: bold; text-transform: uppercase; letter-spacing: .08em; }
        .facts td { padding: 3px 4px; }
        .facts .k { color: #5f6770; width: 17%; }
        .facts .v { font-weight: bold; width: 33%; }
        .grid { margin-top: 10px; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 4px 5px; }
        .grid th { background: #f1ede8; font-size: {{ $size - 1 }}px; text-transform: uppercase; letter-spacing: .04em; }
        .grid td.n, .grid th.n { text-align: center; }
        .part { margin-top: 12px; font-weight: bold; font-size: {{ $size + 1 }}px; color: {{ $accent }}; }
        .fail { color: #b3261e; font-weight: bold; }
        .summary td { border: 1px solid #b9bdc3; padding: 6px; text-align: center; }
        .summary .k { font-size: {{ $size - 1.5 }}px; color: #5f6770; text-transform: uppercase; letter-spacing: .04em; }
        .summary .v { font-size: {{ $size + 3 }}px; font-weight: bold; }
        .remark { margin-top: 12px; border: 1px solid #b9bdc3; padding: 8px; min-height: 42px; }
        .sign { margin-top: 42px; }
        .sign td { text-align: center; padding-top: 4px; border-top: 1px solid #1f2328; }
        .sign td.gap { border: 0; }
        .sign img { max-height: 40px; max-width: 150px; }
        .watermark { position: fixed; top: 42%; left: 0; right: 0; text-align: center; font-size: 64px; font-weight: bold; color: {{ $accent }}; opacity: .07; transform: rotate(-30deg); }
        @if ($screen ?? false)
            /* The designer's preview in a browser: a sheet of the chosen paper
               on a grey desk, scaled down to fit a narrow frame. */
            html { background: #e6e3de; }
            body { width: {{ $look['orientation'] === 'landscape' ? ($look['paper'] === 'letter' ? '279mm' : '297mm') : ($look['paper'] === 'letter' ? '216mm' : '210mm') }}; margin: 16px auto; padding: 14mm 12mm; background: #fff; box-shadow: 0 1px 4px rgba(0,0,0,.15); position: relative; }
            .watermark { position: absolute; }
        @endif
    </style>
    @if ($screen ?? false)
        {{-- Shrink the sheet to the frame's width, so a phone shows the whole page. --}}
        <script>
            const fit = () => {
                document.body.style.zoom = 1;
                document.body.style.zoom = Math.min(1, (window.innerWidth - 16) / (document.body.offsetWidth + 32));
            };
            addEventListener('load', fit);
            addEventListener('resize', fit);
        </script>
    @endif
</head>
<body>
@if ($look['watermark'] !== '')
    <div class="watermark">{{ $look['watermark'] }}</div>
@endif
@foreach ($cards as $card)
    <div class="card">
        @foreach ($design['layout'] as $block)
            @continue(! $block['on'])
            @include('pdf.report-card.'.$block['type'], [
                'card' => $card,
                'block' => $block,
                'design' => $design,
                'letterhead' => $letterhead,
                'n' => $n,
            ])
        @endforeach
    </div>
@endforeach
</body>
</html>
