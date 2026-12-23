{{--
    One identity card (M14-05): single-sided, portrait, 54 × 85.6 mm. Inline
    styles only, in millimetres, so the PDF renderer and the browser preview
    draw the same card.

    Laid out in plain flow, band under band, each band a fixed height adding
    up to the card's 85.6 mm: the PDF renderer does not place absolutely
    positioned boxes reliably inside the table cells an A4 sheet is made of.

      school 15 · title 5 · photo 24.6 · name 10 · details 20.4 · signature 7.4 · bar 1.6
      (84 mm - the renderer's rounding needs the rest, or the bar spills
      onto a page of its own)

    Type is as large as the card allows at six detail lines
    (IdCardLayout::MAX_LINES): read at arm's length, at a gate or a counter.
    The details and the name are the size the school chose on the card design
    (IdCardLayout): 7 pt details, six lines, by default; larger fits fewer.

    A line may be the barcode instead of a detail (IdCardLayout::BARCODE):
    a Code 128 of the admission number or employee code, the library card.

    Needs $card (IdCardService: name, subtitle, photo, lines) and $frame
    (school, place, logo, title, accent, validity, signatory, signature).
--}}
@php
    $accent = $frame['accent'];
@endphp
<div style="width: 54mm; height: 85.6mm; overflow: hidden; background: #ffffff; font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; color: #1f2328;">
    {{-- The school --}}
    <table style="width: 54mm; height: 15mm; border-collapse: collapse; background: {{ $accent }}; color: #ffffff;">
        <tr>
            @if ($frame['logo'])
                <td style="width: 12mm; height: 15mm; padding: 0 0 0 2mm; vertical-align: middle;">
                    <img src="{{ $frame['logo'] }}" alt="" style="width: 10.5mm; height: 10.5mm;">
                </td>
            @endif
            <td style="height: 15mm; padding: 0 1.8mm; vertical-align: middle; text-align: {{ $frame['logo'] ? 'left' : 'center' }};">
                <div style="font-size: 8pt; font-weight: bold; line-height: 1.12;">{{ \Illuminate\Support\Str::limit($frame['school'], 44) }}</div>
                @if ($frame['place'])
                    <div style="font-size: 5.2pt; line-height: 1.2; margin-top: 0.5mm;">{{ \Illuminate\Support\Str::limit($frame['place'], 56) }}</div>
                @endif
            </td>
        </tr>
    </table>

    {{-- What the card is --}}
    <div style="height: 5mm; line-height: 4.8mm; text-align: center; font-size: 6.2pt; font-weight: bold; letter-spacing: 0.2mm; text-transform: uppercase; color: {{ $accent }};">
        {{ $frame['title'] }}
    </div>

    {{-- The face --}}
    <div style="height: 24mm; padding-top: 0.6mm; text-align: center;">
        {{-- inline-block: the app's stylesheet makes images blocks, which would not centre. --}}
        <img src="{{ $card['photo'] }}" alt="" style="display: inline-block; width: 18.5mm; height: 23mm; border: 0.4mm solid {{ $accent }};">
    </div>

    {{-- Who --}}
    <div style="height: 10mm; overflow: hidden; padding: 0.4mm 2mm 0; text-align: center;">
        <div style="font-size: {{ $frame['name_size'] }}pt; font-weight: bold; line-height: 1.12;">{{ \Illuminate\Support\Str::limit($card['name'], $frame['name_chars']) }}</div>
        @if ($card['subtitle'])
            <div style="font-size: 7.2pt; line-height: 1.25; color: {{ $accent }};">{{ \Illuminate\Support\Str::limit($card['subtitle'], 32) }}</div>
        @endif
    </div>

    {{-- The details the design prints: a line each, not table rows - the
         renderer keeps a line's height, where it pads a row. Six fit. --}}
    <div style="height: 20.4mm; overflow: hidden; padding: 0 3mm;">
        @foreach ($card['lines'] as $line)
            @if (isset($line['barcode']))
                {{-- The barcode (the library card): the room of two lines, the
                     bars above and the number under them, centred. --}}
                @php $bars = round($frame['barcode_height'] - 2.3, 2); @endphp
                <div style="height: {{ $frame['barcode_height'] }}mm; overflow: hidden; text-align: center; white-space: nowrap;">
                    {{-- No line box round the bars: font-size 0, or the line height pushes the number out of sight. --}}
                    <div style="height: {{ $bars }}mm; padding-top: 0.3mm; line-height: 0; font-size: 0;"><img src="{{ $line['barcode'] }}" alt="" style="display: inline-block; vertical-align: top; width: {{ $line['width'] }}mm; height: {{ $bars }}mm;"></div>
                    <div style="height: 2mm; line-height: 2mm; font-size: 5pt; letter-spacing: 0.3mm;">{{ $line['text'] }}</div>
                </div>
            @else
                @php [$label, $value] = $line; @endphp
                {{-- One size for label and value, or they sit on different baselines. --}}
                <div style="height: {{ $frame['line_height'] }}mm; line-height: {{ $frame['line_height'] }}mm; font-size: {{ $frame['detail_size'] }}pt; overflow: hidden; white-space: nowrap;">
                    <span style="display: inline-block; vertical-align: top; width: {{ $frame['label_width'] }}mm; color: #5f6770;">{{ $label }}</span><span style="display: inline-block; vertical-align: top; width: {{ $frame['value_width'] }}mm; overflow: hidden; white-space: nowrap; font-weight: bold;">{{ \Illuminate\Support\Str::limit($value, $frame['value_chars'], '…') }}</span>
                </div>
            @endif
        @endforeach
    </div>

    {{-- Valid for, and who signs --}}
    <table style="width: 54mm; height: 7.4mm; border-collapse: collapse;">
        <tr>
            <td style="height: 7.4mm; padding: 0 0 0.7mm 3mm; vertical-align: bottom; font-size: 6pt; color: #5f6770;">{{ $frame['validity'] }}</td>
            <td style="width: 22mm; height: 7.4mm; padding: 0 3mm 0.7mm 0; text-align: center; vertical-align: bottom;">
                @if ($frame['signature'])
                    <img src="{{ $frame['signature'] }}" alt="" style="display: inline-block; max-width: 18mm; max-height: 4.5mm;"><br>
                @endif
                <span style="border-top: 0.2mm solid #1f2328; padding-top: 0.3mm; font-size: 6pt;">{{ $frame['signatory'] }}</span>
            </td>
        </tr>
    </table>

    <div style="height: 1.6mm; background: {{ $accent }};"></div>
</div>
