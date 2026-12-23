{{--
    Book-number stickers (L-11): A4, 24 to a sheet - 3 across, 8 down, each
    70 x 37 mm, the common "24 labels" sheet. A faint dotted line round each
    sticker is where to cut on plain paper; on a label sheet it falls on the
    sheet's own cuts.

    Needs $library, $sheets (lists of 24 slots; null = a sticker already used)
    and $columns from LibraryStickerService::pdf().
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Book stickers') }} — {{ $library->name }}</title>
    <style>
        @page { margin: 0; }
        body { margin: 0; font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; color: #1f2328; }
        .sheet { position: relative; width: 210mm; height: 296mm; page-break-after: always; overflow: hidden; }
        .sheet.last { page-break-after: auto; }
        /* dompdf ignores box-sizing, so the box is the cut line and the
           content sits inside it, placed on its own. */
        .sticker { position: absolute; width: 69.8mm; height: 36.95mm; border: 0.15mm dotted #c9c9c9; overflow: hidden; }
        .inner { position: absolute; top: 2.4mm; left: 4mm; width: 61.8mm; }
        .library { font-size: 6.4pt; letter-spacing: 0.06em; text-transform: uppercase; color: #6b6b6b; white-space: nowrap; overflow: hidden; height: 9pt; }
        .title { font-size: 8pt; font-weight: bold; line-height: 12pt; white-space: nowrap; }
        .barcode { text-align: center; margin-top: 1.6mm; height: 12mm; }
        .barcode img { height: 12mm; max-width: 61mm; }
        .number { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 10pt; font-weight: bold; text-align: center; letter-spacing: 0.08em; margin-top: 0.6mm; }
        .rack { font-size: 6.4pt; color: #6b6b6b; text-align: center; }
    </style>
</head>
<body>
@foreach ($sheets as $s => $slots)
    <div class="sheet {{ $loop->last ? 'last' : '' }}">
        @foreach ($slots as $i => $slot)
            @if ($slot)
                @php
                    $row = intdiv($i, $columns);
                    $col = $i % $columns;
                @endphp
                <div class="sticker" style="top: {{ number_format($row * 37.1, 2, '.', '') }}mm; left: {{ $col * 70 }}mm;">
                    <div class="inner">
                    <div class="library">{{ $library->name }}</div>
                    <div class="title">{{ $slot['title'] }}</div>
                    <div class="barcode">
                        @if ($slot['barcode'])
                            <img src="{{ $slot['barcode'] }}" alt="{{ $slot['number'] }}">
                        @endif
                    </div>
                    <div class="number">{{ $slot['number'] }}</div>
                    @if ($slot['rack'])
                        <div class="rack">{{ __('Shelf') }} {{ $slot['rack'] }}</div>
                    @endif
                    </div>
                </div>
            @endif
        @endforeach
    </div>
@endforeach
</body>
</html>
