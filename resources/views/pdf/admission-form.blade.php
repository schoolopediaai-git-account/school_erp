{{--
    The blank paper admission form (Online Admission, offline path).

    Printed from AdmissionFormCatalogue - the same fields, in the same order,
    as the online form - so a scanned copy is read against the same list
    (ScanExtractionService). Character boxes for the numbers and dates, tick
    boxes for every choice (the school's current list values), a line for
    everything else. The form code, its version and "Page n of N" are drawn
    in the footer of every page (AdmissionPdfService).

    $letterhead, $session, $sections, $documents, $code
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Admission application form') }}</title>
    <style>
        @page { margin: 11mm 12mm 16mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 8.6px; color: #1f2328; line-height: 1.3; }
        table { border-collapse: collapse; }

        .title { width: 100%; margin: 2px 0 6px; }
        .title td { vertical-align: top; }
        .title h1 { margin: 0; font-size: 14px; letter-spacing: .12em; text-transform: uppercase; }
        .title .sub { margin-top: 2px; font-size: 9px; color: #3a4048; }
        .office { border: 1px solid #1f2328; padding: 4px 6px; font-size: 8px; width: 62mm; }
        .office .k { color: #5f6770; text-transform: uppercase; letter-spacing: .06em; font-size: 7px; }
        .office .line { border-bottom: 1px solid #8a9099; height: 11px; margin-bottom: 4px; }
        .photo { width: 32mm; height: 40mm; border: 1px dashed #1f2328; text-align: center; vertical-align: middle; font-size: 7.5px; color: #5f6770; }

        .how { margin: 4px 0 6px; padding: 4px 6px; background: #f3efe6; font-size: 8px; color: #3a4048; }

        .section { margin-top: 7px; }
        .section h2 { page-break-after: avoid; }
        .row { page-break-inside: avoid; }
        .keep { page-break-inside: avoid; }
        .section h2 { margin: 0 0 3px; padding: 3px 6px; background: #362419; color: #ffffff; font-size: 9px; letter-spacing: .12em; text-transform: uppercase; }

        .row { width: 100%; margin: 0; }
        .row td { padding: 3.5px 0 3.5px; vertical-align: top; }
        .label { width: 34%; padding-right: 6px !important; padding-top: 5px !important; color: #1f2328; }
        .label .req { color: #b3261e; }
        .label .when { display: block; font-size: 7px; color: #5f6770; }
        .write { border-bottom: 1px solid #8a9099; height: 13px; }

        .boxes td { width: 4.6mm; height: 5.4mm; border: 1px solid #5f6770; padding: 0 !important; }
        .boxes td.gap { border: 0; width: 2mm; }
        .boxes .hint { border: 0; width: auto; padding-left: 4px !important; font-size: 7px; color: #5f6770; vertical-align: middle; }

        .ticks { width: 100%; table-layout: fixed; }
        .ticks td { padding: 1.5px 6px 1.5px 0 !important; vertical-align: middle; font-size: 8px; }
        .tick { font-size: 13px; line-height: 1; margin-right: 2px; }
        .code { color: #8a9099; font-size: 6.5px; }

        .docs { width: 100%; margin-top: 3px; }
        .docs th { text-align: left; font-size: 7px; letter-spacing: .08em; text-transform: uppercase; color: #5f6770; border-bottom: 1px solid #1f2328; padding: 3px 4px; }
        .docs td { border-bottom: 1px solid #d5d8dc; padding: 3.5px 4px; vertical-align: top; }

        .photos { width: 100%; margin-top: 4px; }
        .photos td { width: 33.3%; text-align: center; padding: 0 4px; }
        .photos .box { height: 42mm; border: 1px dashed #1f2328; font-size: 7.5px; color: #5f6770; padding-top: 18mm; }

        .declare { margin-top: 6px; font-size: 8.4px; line-height: 1.5; }
        .sign { width: 100%; margin-top: 14mm; }
        .sign td { width: 33.3%; text-align: center; padding: 0 6px; font-size: 8px; color: #3a4048; }
        .sign .rule { border-top: 1px solid #1f2328; padding-top: 3px; }
    </style>
</head>
<body>
    @include('pdf.partials.letterhead', ['letterhead' => $letterhead])

    <table class="title">
        <tr>
            <td>
                <h1>{{ __('Application for admission') }}</h1>
                <div class="sub">{{ $session ? __('Session :session', ['session' => $session]) : '' }} &nbsp;·&nbsp; {{ __('Form :code', ['code' => $code]) }}</div>
                <div class="how">
                    {{ __('Write in CAPITAL LETTERS with a black or blue pen, one letter or digit in each box. Tick one box where choices are printed. Fields marked * must be filled. Paste a recent passport-size photograph of the child in the box.') }}
                </div>
                <table class="office">
                    <tr><td class="k">{{ __('For office use') }}</td></tr>
                    <tr><td><span class="k">{{ __('Application no.') }}</span><div class="line"></div></td></tr>
                    <tr><td><span class="k">{{ __('Received on / by') }}</span><div class="line"></div></td></tr>
                </table>
            </td>
            <td style="width: 34mm; text-align: right;">
                <table style="margin-left: auto;"><tr><td class="photo">{{ __('Child’s photograph') }}<br>{{ __('32 × 40 mm') }}</td></tr></table>
            </td>
        </tr>
    </table>

    @foreach ($sections as $section)
        <div class="section">
            <h2>{{ $section['label'] }}</h2>

            @foreach ($section['fields'] as $field)
                @php
                    $when = collect($field['when'])->map(fn ($v, $k) => $k)->first();
                @endphp
                <table class="row">
                    <tr>
                        <td class="label">
                            {{ $field['label'] }}@if ($field['required'] && ! $field['when'])<span class="req"> *</span>@endif
                            @if ($field['when'])
                                <span class="when">
                                    @if (isset($field['when']['emergency_source']))
                                        {{ __('Only if “Someone else” above') }}
                                    @elseif (isset($field['when']['is_single_parent']))
                                        {{ __('Only if a single parent') }}
                                    @elseif (isset($field['when']['is_cwsn']))
                                        {{ __('Only if CWSN') }}
                                    @endif
                                </span>
                            @endif
                        </td>
                        <td>
                            @switch($field['type'])
                                @case('date')
                                    <table class="boxes"><tr>
                                        <td></td><td></td><td class="gap"></td><td></td><td></td><td class="gap"></td><td></td><td></td><td></td><td></td>
                                        <td class="hint">{{ __('DD / MM / YYYY') }}</td>
                                    </tr></table>
                                    @break

                                @case('phone')
                                @case('digits')
                                    <table class="boxes"><tr>
                                        @if ($field['type'] === 'phone')<td class="hint" style="padding: 0 4px 0 0 !important;">+91</td>@endif
                                        @for ($i = 0; $i < (int) $field['digits']; $i++)
                                            <td></td>
                                            @if (($field['digits'] === 12 && in_array($i, [3, 7], true)) || ($field['digits'] === 10 && $i === 4))<td class="gap"></td>@endif
                                        @endfor
                                    </tr></table>
                                    @break

                                @case('flag')
                                    <span class="tick">&#9744;</span>{{ __('Yes') }} &nbsp;&nbsp;&nbsp; <span class="tick">&#9744;</span>{{ __('No') }}
                                    @break

                                @case('lookup')
                                @case('class')
                                @case('prev_class')
                                @case('choice')
                                    @php
                                        $options = $field['options'];
                                        $columns = count($options) > 12 ? 4 : (count($options) > 6 ? 3 : max(1, min(count($options), 6)));
                                        $rows = array_chunk($options, $columns, true);
                                    @endphp
                                    <table class="ticks">
                                        @foreach ($rows as $row)
                                            <tr>
                                                @foreach ($row as $value => $optionLabel)
                                                    <td><span class="tick">&#9744;</span>{{ $optionLabel }}</td>
                                                @endforeach
                                                @for ($i = count($row); $i < $columns; $i++)<td></td>@endfor
                                            </tr>
                                        @endforeach
                                    </table>
                                    @break

                                @default
                                    @if ($field['boxes'])
                                        <table class="boxes"><tr>
                                            @for ($i = 0; $i < (int) $field['boxes']; $i++)<td></td>@endfor
                                        </tr></table>
                                    @else
                                        <div class="write"></div>
                                        @if ($field['key'] === 'permanent_address')
                                            <div class="write" style="margin-top: 5px;"></div>
                                        @endif
                                    @endif
                            @endswitch
                        </td>
                    </tr>
                </table>
            @endforeach
        </div>
    @endforeach

    <div class="section">
        <h2>{{ __('Documents to attach') }}</h2>
        <table class="docs">
            <tr>
                <th style="width: 30%;">{{ __('Document') }}</th>
                <th>{{ __('When it is needed') }}</th>
                <th style="width: 14%;">{{ __('Attached') }}</th>
            </tr>
            @foreach ($documents as $doc)
                <tr>
                    <td>{{ $doc['label'] }}</td>
                    <td>{{ $doc['rule'] }}</td>
                    <td><span class="tick">&#9744;</span></td>
                </tr>
            @endforeach
        </table>
        <div class="how" style="margin-top: 4px;">{{ __('Photocopies are enough; bring the originals to be seen. PDFs uploaded online can be at most 1 MB.') }}</div>
    </div>

    <div class="section keep">
        <h2>{{ __('Photographs') }}</h2>
        <table class="photos">
            <tr>
                <td><div class="box">{{ __('Father’s photograph') }}</div></td>
                <td><div class="box">{{ __('Mother’s photograph') }}</div></td>
                <td><div class="box">{{ __('Family photograph') }}</div></td>
            </tr>
        </table>
    </div>

    <div class="section keep">
        <h2>{{ __('Declaration') }}</h2>
        <p class="declare">{{ __('I declare that the information given in this form is true and complete, and that the documents attached are genuine. I understand that admission may be cancelled if any of it is found to be false.') }}</p>
        <table class="sign">
            <tr>
                <td><div class="rule">{{ __('Place and date') }}</div></td>
                <td><div class="rule">{{ __('Signature of father / guardian') }}</div></td>
                <td><div class="rule">{{ __('Signature of mother / guardian') }}</div></td>
            </tr>
        </table>
    </div>

    <div class="section keep">
        <h2>{{ __('For office use') }}</h2>
        <table class="row">
            <tr><td class="label">{{ __('Documents checked by') }}</td><td><div class="write"></div></td></tr>
            <tr><td class="label">{{ __('Decision') }}</td><td><span class="tick">&#9744;</span>{{ __('Approved') }} &nbsp;&nbsp;&nbsp; <span class="tick">&#9744;</span>{{ __('Rejected') }}</td></tr>
            <tr><td class="label">{{ __('Admission number / class and section') }}</td><td><div class="write"></div></td></tr>
            <tr><td class="label">{{ __('Signature of the principal') }}</td><td><div class="write"></div></td></tr>
        </table>
    </div>
</body>
</html>
