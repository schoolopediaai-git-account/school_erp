{{--
    Character certificates as PDF (M14-04): one A4 page each - one
    certificate, or a whole class's in one file. Each page is its own
    snapshot ($pages: cert, images, letterhead), made into a page by
    pdf/partials/character-certificate, which the screen's preview draws too.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ count($pages) === 1 ? trim($pages[0]['cert']['title'].' '.$pages[0]['cert']['number']) : __('Character certificates') }}</title>
    <style>
        @page { margin: 10mm; }
        body { margin: 0; }
        .page-break { page-break-after: always; }
    </style>
    @include('pdf.partials.character-certificate-style')
</head>
<body>
    @foreach ($pages as $page)
        <div @class(['page-break' => ! $loop->last])>
            @include('pdf.partials.character-certificate', $page)
        </div>
    @endforeach
</body>
</html>
