{{--
    The visitor register for one day (front-desk-module.md §5.2; M23-31):
    school, date, every visit in the order they came in - name, how many,
    mobile, why, whom they met, in, out, how long - and a column for the
    visitor to sign. A4 landscape. Same print styling as the stock slip.
    Data from VisitorController::register().
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Visitor register :date', ['date' => $day->format('d/m/Y')]) }}</title>
    <style>
        @page { margin: 10mm 10mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 8.5px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        .school { text-align: center; }
        .school .name { font-size: 13px; font-weight: bold; letter-spacing: .02em; }
        .school .line { font-size: 7.5px; color: #5f6770; margin-top: 1px; }

        .band { margin-top: 6px; padding: 3px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .10em; }

        .meta { margin-top: 6px; }
        .meta td { padding: 2px 0; }
        .meta .k { font-size: 7px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }
        .meta .v { font-weight: bold; }

        .grid { margin-top: 8px; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 4px 5px; vertical-align: top; }
        .grid th { background: #f1ede8; font-size: 7px; text-transform: uppercase; letter-spacing: .04em; text-align: left; }
        .grid .n { text-align: right; }
        .grid .sub { font-size: 7px; color: #5f6770; }
        .grid tr { page-break-inside: avoid; }
        .grid .sign { height: 9mm; }

        .empty { margin-top: 12px; padding: 10px; border: 1px solid #b9bdc3; text-align: center; color: #5f6770; }

        .foot { margin-top: 6px; font-size: 6.5px; color: #8b9096; }
    </style>
</head>
<body>
    {{-- The school's print header image (Settings → School details) when it has one, else the header made from the details. --}}
    @if (! empty($letterheadImage))
        @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => 277, 'max' => 30, 'alt' => $school?->name])
    @else
        <div class="school">
            <div class="name">{{ $school?->name }}</div>
            @foreach ($letterhead as $line)
                <div class="line">{{ $line }}</div>
            @endforeach
        </div>
    @endif

    <div class="band">{{ __('Visitor register') }}</div>

    <table class="meta">
        <tr>
            <td><span class="k">{{ __('Date') }}</span> <span class="v">{{ $day->format('d/m/Y') }}</span></td>
            <td style="text-align: center;"><span class="k">{{ __('Visits') }}</span> <span class="v">{{ $rows->count() }}</span></td>
            <td style="text-align: right;"><span class="k">{{ __('People') }}</span> <span class="v">{{ $people }}</span></td>
        </tr>
    </table>

    @if ($rows->isEmpty())
        <div class="empty">{{ __('No visitors on this day.') }}</div>
    @else
        <table class="grid">
            <thead>
                <tr>
                    <th style="width:3%">#</th>
                    <th style="width:16%">{{ __('Name') }}</th>
                    <th class="n" style="width:5%">{{ __('People') }}</th>
                    <th style="width:9%">{{ __('Mobile') }}</th>
                    <th style="width:11%">{{ __('Why they came') }}</th>
                    <th style="width:15%">{{ __('To meet') }}</th>
                    <th style="width:6%">{{ __('ID (last 4)') }}</th>
                    <th style="width:5%">{{ __('In') }}</th>
                    <th style="width:5%">{{ __('Out') }}</th>
                    <th style="width:7%">{{ __('Time inside') }}</th>
                    <th style="width:18%">{{ __('Signature') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td>
                            {{ $row->name }}
                            @if ($row->note)
                                <div class="sub">{{ $row->note }}</div>
                            @endif
                        </td>
                        <td class="n">{{ $row->people_count }}</td>
                        <td>{{ $row->mobile ? '+91 '.$row->mobile : '—' }}</td>
                        <td>
                            {{ $purpose($row) }}
                            @if ($row->visitorType)
                                <div class="sub">{{ $row->visitorType->name }}</div>
                            @endif
                        </td>
                        <td>
                            {{ $row->meetStaff?->fullName() ?? '—' }}
                            @if ($row->student)
                                <div class="sub">{{ __('Child: :name', ['name' => $row->student->fullName()]) }}</div>
                            @endif
                        </td>
                        <td>{{ $row->id_proof_last4 ? 'XXXX'.$row->id_proof_last4 : '—' }}</td>
                        <td>{{ $row->inLabel() }}</td>
                        <td>{{ $row->outLabel() ?? '—' }}</td>
                        <td>{{ $row->out_at ? $row->durationLabel() : __('Not marked out') }}</td>
                        <td class="sign"></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="foot">{{ __('Printed :at', ['at' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
