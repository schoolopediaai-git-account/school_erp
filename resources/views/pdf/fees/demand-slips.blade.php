{{--
    Fee demand slip (owner, 2026-12-22): one A4 landscape page a student,
    three same copies side by side (for the parent, the school and the bank),
    not labelled - the owner wants no copy names on them.
    Each ticked fee on its own line, then the fee total, the late fee owing
    as of today and the total to pay. The barcode holds the admission number
    and the total in rupees. The header follows the student's school
    (Letterhead::forStudent). No board (owner: board is never printed).

    $slips  FeeDemandSlipService::slips()
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ __('Fee demand slip') }}</title>
    <style>
        /* As little paper edge as a printer takes (owner, 2026-12-22). */
        @page { margin: 3mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 12px; line-height: 1.25; color: #1f2328; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        .page { page-break-after: always; }
        .page:last-child { page-break-after: auto; }

        .copies > tbody > tr > td { width: 33.33%; vertical-align: top; padding: 0 2.5mm; }
        .copies > tbody > tr > td:first-child { padding-left: 0; }
        .copies > tbody > tr > td:last-child { padding-right: 0; }
        .copies > tbody > tr > td + td { border-left: 1px dashed #8a9099; }

        .school { text-align: center; }
        .school .name { font-size: 15px; font-weight: bold; }
        .school .line { color: #4a5159; font-size: 11px; }

        .band { margin-top: 3px; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-weight: bold; padding: 2px 0; }

        /* Two label-value pairs a row, in boxes; the student and the parent take a whole row. */
        .meta { margin-top: 3px; table-layout: fixed; }
        .meta td { border: 1px solid #b9bdc3; padding: 2px 4px; vertical-align: top; }
        /* Widths from the colgroup: a fixed table takes them from its first row otherwise, a joined one. */
        .meta .k { color: #4a5159; font-size: 10.5px; background: #faf8f5; white-space: nowrap; padding: 2px 3px; }
        .meta .v { font-weight: bold; word-wrap: break-word; }
        .meta .one { white-space: nowrap; }

        .grid { margin-top: 4px; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 2px 4px; }
        .grid th { background: #f1ede8; text-align: left; }
        .grid .n { text-align: right; white-space: nowrap; }
        .grid .sum td { background: #faf8f5; }
        .grid .total td { font-weight: bold; font-size: 13px; background: #f1ede8; }

        .pay td { padding: 4px 0 0; }
        .pay .k { width: 34%; color: #4a5159; }
        .pay .blank { border-bottom: 1px solid #8a9099; }

        .barcode { text-align: center; margin-top: 6px; }
        .barcode img { height: 30px; max-width: 100%; }
        .barcode .text { font-size: 11px; letter-spacing: 1px; }
        .note { margin-top: 4px; font-size: 10px; color: #4a5159; text-align: center; }
    </style>
</head>
<body>
@php $money = fn ($v) => number_format((float) $v, 2); @endphp

@foreach ($slips as $slip)
    @php $head = $slip['letterhead']; @endphp
    <div class="page">
        <table class="copies">
            <tr>
                {{-- Three same copies, unlabelled (owner, 2026-12-22). --}}
                @for ($copy = 0; $copy < 3; $copy++)
                    <td>
                        @if (! empty($head['image']))
                            @include('pdf.partials.header-image', ['image' => $head['image'], 'width' => 94, 'max' => 20, 'fit' => true, 'gap' => '1mm', 'alt' => $head['name']])
                        @else
                            <div class="school">
                                @if (! empty($head['logo']))<img src="{{ $head['logo'] }}" alt="" style="float: left; max-height: 32px; max-width: 40px;">@endif
                                <div class="name">{{ $head['name'] }}</div>
                                @foreach ($head['lines'] as $l)
                                    <div class="line">{{ $l }}</div>
                                @endforeach
                            </div>
                        @endif

                        <div class="band">{{ __('Fee demand slip') }}</div>

                        <table class="meta">
                            <colgroup><col style="width: 17%"><col style="width: 35%"><col style="width: 14%"><col style="width: 34%"></colgroup>
                            <tr><td class="k">{{ __('Fee period') }}</td><td class="v" colspan="3">{{ $slip['period'] !== '' ? $slip['period'] : '—' }}</td></tr>
                            <tr>
                                <td class="k">{{ __('Date') }}</td><td class="v one">{{ today()->format('d M Y') }}</td>
                                <td class="k">{{ __('Last date') }}</td><td class="v one">{{ $slip['last_date']->format('d M Y') }}</td>
                            </tr>
                            <tr>
                                <td class="k">{{ __('Adm. no.') }}</td><td class="v one">{{ $slip['admission_no'] }}</td>
                                <td class="k">{{ __('Mobile') }}</td><td class="v one">{{ $slip['mobile'] !== '' ? $slip['mobile'] : '—' }}</td>
                            </tr>
                            <tr><td class="k">{{ __('Class') }}</td><td class="v" colspan="3">{{ $slip['class'] }}</td></tr>
                            <tr><td class="k">{{ __('Student') }}</td><td class="v" colspan="3">{{ $slip['name'] }}</td></tr>
                            <tr><td class="k">{{ $slip['parent']['label'] ?? __('Parent') }}</td><td class="v" colspan="3">{{ $slip['parent']['name'] ?? '—' }}</td></tr>
                        </table>

                        <table class="grid">
                            <thead>
                                <tr><th>{{ __('Particulars') }}</th><th class="n">{{ __('Amount') }}</th></tr>
                            </thead>
                            <tbody>
                                @foreach ($slip['lines'] as $line)
                                    <tr><td>{{ $line['label'] }}</td><td class="n">{{ $money($line['amount']) }}</td></tr>
                                @endforeach
                                <tr class="sum"><td>{{ __('Net payable') }}</td><td class="n">{{ $money($slip['fees']) }}</td></tr>
                                <tr class="sum"><td>{{ __('Late fee (as of today)') }}</td><td class="n">{{ $money($slip['fine']) }}</td></tr>
                                <tr class="total"><td>{{ __('Total') }}</td><td class="n">{{ $money($slip['total']) }}</td></tr>
                            </tbody>
                        </table>

                        <table class="pay">
                            <tr><td class="k">{{ __('Cheque / DD no.') }}</td><td class="blank">&nbsp;</td></tr>
                            <tr><td class="k">{{ __('Cheque date') }}</td><td class="blank">&nbsp;</td></tr>
                            <tr><td class="k">{{ __('Bank and branch') }}</td><td class="blank">&nbsp;</td></tr>
                            <tr><td class="k">{{ __('Depositor’s sign') }}</td><td class="blank">&nbsp;</td></tr>
                        </table>

                        <div class="barcode">
                            @if ($slip['barcode'])
                                <img src="{{ $slip['barcode'] }}" alt="">
                            @endif
                            <div class="text">{{ $slip['barcode_text'] }}</div>
                        </div>
                        <div class="note">{{ __('The late fee goes up after the last date.') }}</div>
                    </td>
                @endfor
            </tr>
        </table>
    </div>
@endforeach
</body>
</html>
