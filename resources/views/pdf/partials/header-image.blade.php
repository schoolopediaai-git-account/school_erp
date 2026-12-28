{{--
    The school's print header image (Settings → School details) at the top of
    a PDF, in place of the header made from the name and address lines.

    $image  PNG data URI (Letterhead::for()['image'] or heading()['image'])
    $width  the page's printable width in mm (A4 portrait with 10mm margins = 190)
    $max    the tallest it may be, in mm - a receipt keeps it small so two
            copies still fit on one sheet
    $alt    the school's name, for the PDF's text layer
    $src    what the <img> says instead of the picture itself, when the paper
            keeps it once (PrintablePdf::withImages())

    $fit    true for a receipt or slip: full width when the image stays
            under $max, else exactly $max tall

    Every report and admit card prints it at 60% of the page's width,
    centred, the same every time - never sized to the image (owner,
    2026-12-06, 75% then 60%). Only the width is fixed, so the picture keeps its shape.
--}}
@php
    $headerRatio = \App\Support\Printing\Letterhead::ratio($image);
    $headerWidth = (float) ($width ?? 190);
    $headerMax = (float) ($max ?? 30);
    $headerFull = $headerRatio === null || $headerWidth * $headerRatio <= $headerMax;
    $headerStyle = ($fit ?? false)
        ? ($headerFull ? 'width: 100%;' : 'height: '.$headerMax.'mm;')
        : 'width: 60%; height: auto;';
@endphp
<div class="print-header-image" style="text-align: center; margin: 0 0 {{ $gap ?? '2mm' }};">
    <img src="{{ $src ?? $image }}" alt="{{ $alt ?? '' }}" style="display: block; margin: 0 auto; {{ $headerStyle }}">
</div>
