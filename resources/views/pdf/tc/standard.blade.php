{{--
    Transfer certificate - the standard layout (M14-02): the 23 numbered items
    of the CBSE pattern, as the school's previous system printed them.

    This file is one board-wise variant (App\Support\Printing\TcFormats). A
    board whose TC differs gets its own file beside this one; nothing here
    asks which board the school follows (ADR-019).

    It prints $tc - the snapshot frozen when the TC was issued - and nothing
    else: no model, no lookup, no "now". That is what makes a reprint next
    year the same document. $letterhead is the header as it was that day.
    $draft marks a preview of a TC not issued yet.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ trim($tc['title'].' '.$tc['number']) }}</title>
    <style>
        @page { margin: 12mm 14mm 12mm 14mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #1f2328; line-height: 1.35; }
        table { width: 100%; border-collapse: collapse; }

        .title { margin: 4px 0 6px; padding: 5px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328;
            text-align: center; font-size: 13px; font-weight: bold; text-transform: uppercase; letter-spacing: .14em; }

        .head td { padding: 2px 0; vertical-align: top; width: 33.33%; }
        .head .k { font-size: 7.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .06em; }
        .head .v { font-weight: bold; font-size: 10px; }

        .items { margin-top: 8px; }
        .items td { padding: 3.5px 0; vertical-align: top; border-bottom: 1px dotted #b9bdc3; }
        .items .n { width: 6%; font-weight: bold; }
        .items .l { width: 50%; padding-right: 8px; color: #3a4048; }
        .items .v { font-weight: bold; }
        .items .words { font-weight: normal; color: #3a4048; }

        .draft { margin: 6px 0; padding: 5px; border: 2px solid #b3261e; color: #b3261e; text-align: center;
            font-weight: bold; letter-spacing: .1em; text-transform: uppercase; font-size: 11px; }

        .sign { margin-top: 16mm; }
        .sign td { width: 33.33%; padding: 4px 6px 0; vertical-align: top; text-align: center; font-size: 8.5px; color: #3a4048; }
        .sign .rule { border-top: 1px solid #1f2328; padding-top: 4px; }

        .note { margin-top: 8px; font-size: 8.5px; font-weight: bold; }
    </style>
</head>
<body>
    @include('pdf.partials.letterhead', ['letterhead' => $letterhead])

    <div class="title">{{ $tc['title'] }}</div>

    @if ($draft)
        <div class="draft">{{ __('Draft — not issued, not valid') }}</div>
    @endif

    {{-- Affiliation No., School Code, TC Sl. No., then Admission No. and PEN. --}}
    <table class="head">
        @foreach (array_chunk($tc['header'], 3) as $row)
            <tr>
                @foreach ($row as $cell)
                    <td>
                        <span class="k">{{ $cell['label'] }}</span><br>
                        <span class="v">{{ $cell['value'] !== '' ? $cell['value'] : '—' }}</span>
                    </td>
                @endforeach
                @for ($i = count($row); $i < 3; $i++)
                    <td></td>
                @endfor
            </tr>
        @endforeach
    </table>

    <table class="items">
        @foreach ($tc['items'] as $item)
            <tr>
                <td class="n">{{ $item['no'] }}.</td>
                <td class="l">{{ $item['label'] }}</td>
                <td class="v">
                    @if (isset($item['list']))
                        {{-- Numbered, one line: "1. English  2. Hindi  3. Mathematics". --}}
                        @forelse ($item['list'] as $subject)
                            {{-- The number stays with its subject when a line wraps. --}}
                            {{ $loop->iteration }}.&nbsp;{{ $subject }}@if (! $loop->last)&nbsp;&nbsp; @endif
                        @empty
                            —
                        @endforelse
                    @else
                        {{ $item['value'] !== '' ? $item['value'] : '—' }}
                        @if (! empty($item['words']))
                            <br><span class="words">({{ $item['words'] }})</span>
                        @endif
                    @endif
                </td>
            </tr>
        @endforeach
    </table>

    <table class="sign">
        <tr>
            @foreach ($tc['signatures'] as $signature)
                <td><div class="rule">{{ $signature }}</div></td>
            @endforeach
        </tr>
    </table>

    <p class="note">{{ $tc['note'] }}</p>
</body>
</html>
