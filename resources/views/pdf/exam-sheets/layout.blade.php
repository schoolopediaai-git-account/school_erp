{{--
    The frame of the consolidated class sheets (ExamSheetController): one
    landscape page style, the grid every sheet is drawn in, and the page
    breaks between students' pages. Each sheet fills 'body'.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>@yield('title')</title>
    <style>
        @page { margin: 8mm 7mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #1f2328; margin: 0; }
        table { border-collapse: collapse; }
        .page { page-break-before: always; }
        .page.first { page-break-before: auto; }
        .sheet-title { margin: 0 0 6px; text-align: center; font-size: 12px; font-weight: bold; }
        .grid { width: 100%; }
        .grid th, .grid td { border: 1px solid #6b7178; padding: 2px 3px; vertical-align: middle; }
        .grid th { background: #f1ede8; font-size: 8px; font-weight: bold; text-align: center; }
        .grid th.lead { text-align: left; white-space: nowrap; }
        /* The letterhead row at the head of a sheet's table: repeated on every page, drawn as no cell. */
        .grid th.repeat { border: 0 !important; background: transparent !important; padding: 0 0 4px !important; font-size: 10px; font-weight: normal; text-transform: none; letter-spacing: 0; text-align: center; }
        .grid th.repeat td, .grid th.repeat th { border: 0 !important; background: transparent !important; height: auto !important; }
        .grid td.lead { font-weight: bold; white-space: nowrap; }
        .grid td.n { text-align: center; font-weight: bold; }
        .grid td.sub { font-weight: bold; text-align: center; }
        .grid tr { page-break-inside: avoid; }
        .who { width: 100%; }
        .who td { border: 0; padding: 2px 4px; font-weight: bold; vertical-align: middle; }
        .who .photo { width: 52px; }
        .who td.half { width: 45%; }
        .who .photo img { width: 46px; max-height: 58px; border: 1px solid #b9bdc3; }
        .facts { width: 100%; table-layout: fixed; }
        .facts td { width: 20%; }
        .facts td { border: 0; padding: 1px 4px; font-weight: bold; }
        .k { color: #5f6770; font-weight: normal; }
        .tag { font-size: 7px; font-weight: bold; color: #8a4b1f; border: 1px solid #8a4b1f; padding: 0 2px; }
        .gap td { border: 0; height: 8px; padding: 0; }
        .key { margin-top: 5px; font-size: 7.5px; color: #5f6770; }
    </style>
</head>
<body>
@yield('body')
</body>
</html>
