{{--
    The top of every page of a consolidated sheet: the school's letterhead
    (in place of the old ERP's banner image) and the sheet's title line.
    $letterhead, $session, $title (optional; default the old sheets' words),
    $later (true on every page but the first: its letterhead is printed - on
    paper and in the PDF - but not shown again on the print view's screen,
    as in the old ERP).
--}}
<div class="{{ ($later ?? false) ? 'pv-print-only' : '' }}">@include('pdf.partials.letterhead', ['letterhead' => $letterhead, 'pageWidth' => 277])</div>
@if (($title ?? null) !== '')
    {{-- The old sheets' session line is part of the header: once on screen too. A sheet's own title (its class and section) shows on every page. --}}
    <div class="sheet-title {{ ($later ?? false) && ! isset($title) ? 'pv-print-only' : '' }}">{{ $title ?? __('Consolidated Sheet for Session :session', ['session' => $session]) }}</div>
@endif
