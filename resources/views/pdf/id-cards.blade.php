{{--
    Identity cards as PDF (M14-05).

      sheet  A4, nine cards a page (three by three) with a hairline to cut on
             - for an ordinary printer and a paper cutter or laminator
      card   one card a page, the page the card's own size - for a PVC card
             printer

    Needs $cards, $frame and $format from IdCardService::pdf().
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $frame['title'] }}</title>
    <style>
        @if ($format === 'card')
            @page { margin: 0; }
            body { margin: 0; }
            .page { page-break-after: always; }
            .page:last-child { page-break-after: auto; }
        @else
            @page { margin: 9mm 10mm; }
            body { margin: 0; }
            .sheet { border-collapse: separate; border-spacing: 5mm 4mm; margin: 0 auto; page-break-after: always; }
            .sheet:last-child { page-break-after: auto; }
            /* The dashed line round each card is where to cut. */
            /* Only the sheet's own cells - not the tables inside a card. */
            td.slot { width: 54mm; height: 85.6mm; padding: 0; vertical-align: top; border: 0.2mm dashed #9aa0a6; }
            td.slot-empty { width: 54mm; border: 0; }
        @endif
    </style>
</head>
<body>
@if ($format === 'card')
    @foreach ($cards as $card)
        <div class="page">@include('pdf.partials.id-card', ['card' => $card, 'frame' => $frame])</div>
    @endforeach
@else
    @foreach (array_chunk($cards, 9) as $sheet)
        <table class="sheet">
            @foreach (array_chunk($sheet, 3) as $row)
                <tr>
                    @foreach ($row as $card)
                        <td class="slot">@include('pdf.partials.id-card', ['card' => $card, 'frame' => $frame])</td>
                    @endforeach
                    @for ($i = count($row); $i < 3; $i++)
                        <td class="slot-empty"></td>
                    @endfor
                </tr>
            @endforeach
        </table>
    @endforeach
@endif
</body>
</html>
