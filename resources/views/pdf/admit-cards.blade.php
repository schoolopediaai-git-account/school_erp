{{--
    Admit cards as PDF: A4 portrait, in one of three layouts (owner,
    2026-12-04, as in the old ERP):
      two    - two students a page, each card half the page, a dashed line
               between them to cut along (the default);
      copies - the same student's card twice on a page (student and office);
      one    - one bigger card a page.

    Each card: the school's letterhead, ADMIT CARD with the exam name the
    school chose (none when it chose none) and the session, the student's
    details beside a photo box (an empty framed box when there is no
    photograph - a card is never left out for that), the papers with their
    day, time, room and a box for the invigilator to sign, the school's
    numbered instructions, and the signatures (the ones switched on, and the principal's).

    A half card holds about ten papers and four instructions: small type,
    tight rows. Tables only - dompdf has no flex or grid.

    Every card fills its share of the A4 sheet - half a page, or the whole
    page for "one" (owner, 2026-12-06): what is left over goes into the
    papers' rows. In the PDF AdmitCardService::fill() measures the cards and
    adds <style id="ac-fill">; on the printable view the script at the end
    does the same in the browser (again after every text size, paper or
    margin change), written in plain ES5 so older browsers print it too.

    The title band, the instructions and the three signatures are laid out
    as in the old ERP (owner, 2026-12-06). Like the old ERP, a half-page card
    whose content is too tall is printed smaller: $scale (AdmitCardService::
    pdf() measures the longest card) multiplies every half-card font size.

    Needs $exam, $pages (cards grouped a page each, AdmitCardService::pdf()),
    $layout, $instructions, $letterhead, $scale (1 = as designed) and $colours
    (the ERP theme's deep and tint - AppearanceService::printColours()).
--}}
@php
    $scale ??= 1.0;
    $colours ??= \App\Services\AppearanceService::PRINT_COLOURS[\App\Services\AppearanceService::DEFAULT_BRAND];
    $f = fn (float $px): string => round($px * $scale, 2).'px';
    $showAdmissionNo ??= true;
    $principalSignature ??= null;

    // The signature lines switched on, then the principal's, left to right
    // (owner, 2026-12-07). A line switched off leaves no gap: the rest move
    // up. Each is as wide as three were (30%) while that fits, narrower when
    // four share the row; the room left is shared by the gaps between them,
    // and the principal's stays at the right edge.
    $signLines ??= ['student', 'class_teacher', 'principal'];
    $signLabels = [
        'student' => __('Student’s Signature'),
        'class_teacher' => __('Class Teacher'),
        'accounts' => __('Accounts'),
        'principal' => __('Principal'),
    ];
    $signCount = count($signLines);
    $signWidth = round(min(30, (100 - 5 * ($signCount - 1)) / $signCount), 2);
    $signGap = $signCount > 1 ? round((100 - $signWidth * $signCount) / ($signCount - 1), 2) : 0;
    // The principal alone: the room on the left is one gap.
    $signCells = [];
    if ($signCount === 1) {
        $signGap = 100 - $signWidth;
        $signCells[] = 'gap';
    }
    foreach ($signLines as $i => $line) {
        if ($i > 0) {
            $signCells[] = 'gap';
        }
        $signCells[] = $line;
    }
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Admit cards') }} — {{ $exam->name }}</title>
    <style>
        /* One margin all round, as the printable view pads its sheet; .page keeps the sides 10 mm. */
        @page { margin: 6mm; }
        body { margin: 0; font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: {{ $f(10.5) }}; line-height: 1.25; color: #1f2328; }
        .page { page-break-after: always; padding: 0 4mm; }
        .page:last-child { page-break-after: auto; }
        /* As tall as its content, as in the old ERP; AdmitCardService::pdf() makes $scale small enough that two fit a page. */
        .card { page-break-inside: avoid; border: 0.3mm solid {{ $colours['deep'] }}; padding: 3mm 4mm 1mm; }
        .cut { height: 0; border-top: 0.3mm dashed #9aa0a6; margin: 2.5mm 0; }
        /* The made header's logo is kept small; the school's header image is 60% wide (pdf/partials/header-image). */
        .letterhead table img { max-height: 52px !important; }
        /* Shrunk with the rest of a too-tall half card, as the old ERP's zoom does. */
        .letterhead .print-header-image img { width: {{ round(60 * $scale, 1) }}% !important; }
        .layout-one .letterhead .print-header-image img { width: 60% !important; }
        /* The old ERP's title band: exam name, ADMIT CARD, session - white on the ERP theme's deep colour. */
        .title { margin: 1.5mm 0; padding: 1mm; text-align: center; background: {{ $colours['deep'] }}; color: #fff; font-weight: bold; letter-spacing: 2px; font-size: {{ $f(12.3) }}; line-height: 1.2; }
        /*
            The band's colour is printed, not dropped as a browser drops
            backgrounds by default (that left white text on white paper).
            On a black-and-white printer it prints as a dark grey band, the
            text staying white; where the printer reports monochrome the band
            is plain black with white text (owner, 2026-12-07).
        */
        .title, .papers th { -webkit-print-color-adjust: exact; print-color-adjust: exact; color-adjust: exact; }
        @media print and (monochrome) {
            .title { background: #000; color: #fff; }
            .papers th { background: #e6e6e6; }
            .rules-head { color: #000; }
            .card { border-color: #000; }
        }
        .title .exam-name { display: block; letter-spacing: 1px; text-transform: uppercase; font-size: {{ $f(13) }}; }
        .title .session { display: block; letter-spacing: .5px; font-weight: normal; font-size: {{ $f(10.5) }}; }
        table { border-collapse: collapse; width: 100%; }
        .details td { padding: 0.3px 3px 0.3px 0; vertical-align: top; line-height: 1.1; }
        .details .label { color: #5f6770; white-space: nowrap; width: 26mm; }
        .details .value.half { width: 56mm; }
        .details .value { font-weight: bold; }
        .photo { width: {{ round(20 * $scale, 1) }}mm; height: {{ round(24 * $scale, 1) }}mm; border: 0.3mm solid #5f6770; text-align: center; vertical-align: middle; color: #9aa0a6; font-size: {{ $f(9) }}; }
        .photo img { width: {{ round(20 * $scale, 1) }}mm; height: {{ round(24 * $scale, 1) }}mm; }
        .papers { margin-top: 1.5mm; }
        .papers th { background: {{ $colours['tint'] }}; border: 0.2mm solid #b9a89a; padding: 1.5px 3px; white-space: nowrap; font-size: {{ $f(9.5) }}; text-align: left; text-transform: uppercase; letter-spacing: .04em; }
        .papers td { border: 0.2mm solid #b9a89a; padding: 0.3px 3px; line-height: 1.05; font-size: {{ $f(9.8) }}; }
        .papers .num { width: 7mm; text-align: center; }
        .papers .date { width: 17mm; white-space: nowrap; }
        .papers .day { width: 9mm; }
        .papers .time { width: 33mm; white-space: nowrap; }
        .papers .room { width: 16mm; }
        .papers .sign { width: 34mm; }
        .rules-head { margin-top: 1.5mm; color: {{ $colours['deep'] }}; font-size: {{ $f(9.5) }}; font-weight: bold; text-transform: uppercase; letter-spacing: .04em; }
        /* One column, numbered, as in the old ERP. */
        .rules { margin: 0.5mm 0 0; padding-left: 4.5mm; font-size: {{ $f(9.3) }}; color: #3b4148; }
        .rules li { margin: 0; padding: 0; }
        /* The old ERP's signatures: room to sign, then a line each, the name bold under it. Widths are worked out above ($signWidth, $signGap). */
        .signs { margin-top: {{ round(28 * $scale) + 10 }}px; table-layout: fixed; }
        .signs td { border-top: 0.3mm solid #000; padding-top: 1mm; text-align: center; font-weight: bold; font-size: {{ $f(10) }}; }
        .signs td.gap { border-top: 0; }
        /* The principal's signature sits in the room above the line (a little more than the gap had).  */
        .signs.has-sign { margin-top: 10px; }
        /* 20% bigger than the room the gap had (owner, 2026-12-06); the rows give up the difference when the card fills its sheet. */
        .signs .sign-images td { border-top: 0; padding: 0; vertical-align: bottom; text-align: center; height: {{ round(28 * 1.2 * $scale) }}px; }
        .signs .sign-images img { max-height: {{ round(28 * 1.2 * $scale) }}px; max-width: 100%; }
        .layout-one .signs.has-sign { margin-top: 10px; }
        .layout-one .signs .sign-images td { height: 60px; }
        .layout-one .signs .sign-images img { max-height: 60px; }

        /* One card a page: the whole page, bigger type. */
        .layout-one .card { height: auto; padding: 6mm 7mm 8mm; font-size: 16px; }
        .layout-one .letterhead table img { max-height: 90px !important; }
        .layout-one .title { font-size: 19px; padding: 1.5mm; margin: 3mm 0; }
        .layout-one .title .exam-name { font-size: 20px; }
        .layout-one .title .session { font-size: 16px; }
        .layout-one .details td { padding: 2px 4px 2px 0; }
        .layout-one .details .label { width: 30mm; }
        .layout-one .details .value.half { width: 48mm; }
        .layout-one .papers th { white-space: normal; }
        .layout-one .papers .sign { width: 26mm; }
        .layout-one .photo, .layout-one .photo img { width: 28mm; height: 34mm; }
        .layout-one .papers { margin-top: 3mm; }
        .layout-one .papers th { font-size: 14.5px; padding: 3px 4px; }
        .layout-one .papers td { font-size: 15.5px; padding: 2.5px 4px; }
        .layout-one .rules-head { margin-top: 3mm; font-size: 15px; }
        .layout-one .rules { font-size: 15px; }
        .layout-one .rules li { margin-bottom: 0.8mm; }
        .layout-one .signs { margin-top: 60px; }
        .layout-one .signs td { font-size: 15.5px; }
    </style>
    {{-- The browser's own fill (see the note at the top): ES5 only. In <head>, as dompdf gives a script after the cards a page of its own. --}}
<script>
(function () {
    var CUT_MM = {{ \App\Services\AdmitCardService::CUT_MM }}, SAFETY_MM = {{ \App\Services\AdmitCardService::FILL_SAFETY_MM }},
        body, whole;

    function cells(card) { return card.querySelectorAll('.papers tbody td'); }

    function fit() {
        body = document.body;
        whole = (' ' + body.className + ' ').indexOf(' layout-one ') !== -1;
        var server = document.getElementById('ac-fill'), cards = document.querySelectorAll('.card'), i, j, td;
        if (server && server.parentNode) { server.parentNode.removeChild(server); }
        var h = parseFloat(body.getAttribute('data-pv-h')) || 297,
            m = body.getAttribute('data-pv-margin'),
            margin = m ? parseFloat(m) : (parseFloat(body.getAttribute('data-own-margin')) || 6),
            room = h - 2 * margin - SAFETY_MM,
            target = whole ? room : (room - CUT_MM) / 2;

        for (i = 0; i < cards.length; i++) {
            td = cells(cards[i]);
            for (j = 0; j < td.length; j++) { td[j].style.paddingTop = ''; td[j].style.paddingBottom = ''; }
        }
        for (i = 0; i < cards.length; i++) {
            var card = cards[i], probe = document.createElement('div');
            // 100 mm in the card's own pixels, so screen zoom does not matter.
            probe.style.cssText = 'position:absolute;visibility:hidden;width:1px;height:100mm;';
            card.appendChild(probe);
            var perMm = probe.offsetHeight / 100;
            card.removeChild(probe);
            var extra = target * perMm - card.offsetHeight,
                rows = card.querySelectorAll('.papers tbody tr').length || 1;
            if (!perMm || extra <= 0) { continue; }
            var add = extra / rows / 2;
            td = cells(card);
            for (j = 0; j < td.length; j++) {
                var cs = window.getComputedStyle(td[j]);
                td[j].style.paddingTop = ((parseFloat(cs.paddingTop) || 0) + add).toFixed(2) + 'px';
                td[j].style.paddingBottom = ((parseFloat(cs.paddingBottom) || 0) + add).toFixed(2) + 'px';
            }
        }
    }

    // The printable view's bar calls these after every change it makes.
    window.pvAfterChange = window.pvAfterChange || [];
    window.pvAfterChange.push(fit);
    if (window.addEventListener) { window.addEventListener('load', fit); } else if (window.attachEvent) { window.attachEvent('onload', fit); }
})();
</script>
</head>
<body class="layout-{{ $layout }}" data-own-margin="6">
@php $cardNo = 0; @endphp
@foreach ($pages as $page)
    <div class="page">
        @foreach ($page as $i => $card)
            @if ($i > 0)
                <div class="cut"></div>
            @endif
            <div class="card card-{{ ++$cardNo }}" data-rows="{{ max(1, count($card['papers'])) }}">
                <div class="letterhead" data-pv-section="Letterhead">@include('pdf.partials.letterhead', ['letterhead' => $letterhead])</div>

                <div class="title" data-pv-section="Title">
                    @if (filled($card['exam']))
                        <span class="exam-name">{{ $card['exam'] }}</span>
                    @endif
                    {{ __('ADMIT CARD') }}
                    @if ($card['session'])
                        <span class="session">{{ __('Session') }} {{ $card['session'] }}</span>
                    @endif
                </div>

                <table data-pv-section="Student details">
                    <tr>
                        <td style="vertical-align: top; padding-right: 4mm;">
                            <table class="details">
                                {{-- Four lines, two facts each, so the card keeps room for its papers.
                                     The right-hand facts move up a line when the admission no. is switched off. --}}
                                @php
                                    $left = [
                                        [__('Name'), $card['name']],
                                        [__('Class'), $card['class'].($card['section'] ? ' – '.$card['section'] : '')],
                                        [__('Father’s name'), $card['father'] ?: '—'],
                                        [__('Mother’s name'), $card['mother'] ?: '—'],
                                    ];
                                    $right = array_values(array_filter([
                                        $showAdmissionNo ? [__('Admission no.'), $card['admission_no'] ?: '—'] : null,
                                        [__('Roll no.'), $card['roll_no'] ?: '—'],
                                        [__('Date of birth'), $card['dob'] ?: '—'],
                                        [__('Gender'), ($card['gender'] ?? null) ?: '—'],
                                    ]));
                                @endphp
                                @foreach ($left as $n => [$label, $value])
                                    <tr>
                                        <td class="label">{{ $label }}</td>
                                        <td class="value half">{{ $value }}</td>
                                        <td class="label">{{ $right[$n][0] ?? '' }}</td>
                                        <td class="value">{{ $right[$n][1] ?? '' }}</td>
                                    </tr>
                                @endforeach
                            </table>
                        </td>
                        <td class="photo">
                            @if ($card['photo'])
                                <img src="{{ $card['photo'] }}" alt="">
                            @else
                                {{ __('Paste photo') }}
                            @endif
                        </td>
                    </tr>
                </table>

                <table class="papers" data-pv-section="Subjects">
                    <thead>
                        <tr>
                            <th class="num">{{ __('S.No') }}</th>
                            <th>{{ __('Subject') }}</th>
                            <th class="date">{{ __('Date') }}</th>
                            <th class="day">{{ __('Day') }}</th>
                            <th class="time">{{ __('Time') }}</th>
                            <th class="room">{{ __('Room') }}</th>
                            <th class="sign">{{ __('Invigilator’s sign') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($card['papers'] as $n => $paper)
                            <tr>
                                <td class="num">{{ $n + 1 }}</td>
                                <td>{{ $paper['subject'] }}</td>
                                <td class="date">{{ $paper['date'] }}</td>
                                <td class="day">{{ $paper['day'] }}</td>
                                <td class="time">{{ $paper['time'] }}</td>
                                <td class="room">{{ $paper['room'] }}</td>
                                <td class="sign"></td>
                            </tr>
                        @empty
                            <tr><td colspan="7" style="text-align: center; color: #5f6770;">{{ __('No subjects are set for this exam yet.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>

                @if (count($instructions))
                <div data-pv-section="Instructions">
                    <div class="rules-head">{{ __('Instructions') }}</div>
                    <ol class="rules">
                        @foreach ($instructions as $point)
                            <li>{{ $point }}</li>
                        @endforeach
                    </ol>
                </div>
                @endif

                <table @class(['signs', 'has-sign' => $principalSignature]) data-pv-section="Signatures">
                    @if ($principalSignature)
                        {{-- The principal's scanned signature, just above their line, in the room the gap above it had. --}}
                        <tr class="sign-images">
                            @foreach ($signCells as $cell)
                                @if ($cell === 'gap')
                                    <td class="gap" style="width: {{ $signGap }}%"></td>
                                @elseif ($cell === 'principal')
                                    <td style="width: {{ $signWidth }}%"><img src="{{ $principalSignature }}" alt="{{ __('Principal’s signature') }}"></td>
                                @else
                                    <td style="width: {{ $signWidth }}%"></td>
                                @endif
                            @endforeach
                        </tr>
                    @endif
                    <tr>
                        @foreach ($signCells as $cell)
                            @if ($cell === 'gap')
                                <td class="gap" style="width: {{ $signGap }}%"></td>
                            @else
                                <td style="width: {{ $signWidth }}%">{{ $signLabels[$cell] }}</td>
                            @endif
                        @endforeach
                    </tr>
                </table>
            </div>
        @endforeach
    </div>
@endforeach
</body>
</html>
