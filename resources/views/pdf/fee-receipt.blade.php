{{--
    Fee receipt (M08-10). Two copies on one page - the school's and the
    parent's - because every counter wants both, and a school that has to print
    twice will print once.

    Everything here is read from what was stored when the money was taken. The
    head names and amounts on the lines are frozen copies, so a reprint months
    later reads exactly as the original did, whatever the price list says by
    then (M08-18).
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Receipt :no', ['no' => $receipt->receipt_no]) }}</title>
    <style>
        @page { margin: 10mm 10mm; }
        * { box-sizing: border-box; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        .copy { padding-bottom: 6mm; }
        .copy + .copy { border-top: 1px dashed #9aa0a6; padding-top: 6mm; }

        .school { text-align: center; }
        .school .name { font-size: 15px; font-weight: bold; letter-spacing: .02em; }
        .school .line { font-size: 8px; color: #5f6770; margin-top: 1px; }

        .band { margin-top: 6px; padding: 4px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .10em; }
        .band .for { float: right; font-weight: normal; font-size: 8px; letter-spacing: .04em; text-transform: none; color: #5f6770; }

        .meta { margin-top: 8px; }
        .meta td { padding: 2px 0; vertical-align: top; }
        .meta .k { width: 20%; font-size: 7.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }
        .meta .v { width: 30%; font-weight: bold; }

        .grid { margin-top: 8px; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 4px 5px; }
        .grid th { background: #f1ede8; font-size: 7.5px; text-transform: uppercase; letter-spacing: .04em; text-align: left; }
        .grid .n { text-align: right; }
        .grid tfoot td { background: #faf8f5; font-weight: bold; }

        .words { margin-top: 6px; font-size: 8.5px; }
        .words .k { font-size: 7.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }

        .cancelled { margin-top: 8px; padding: 4px 6px; border: 1px solid #b3261e; color: #b3261e; font-weight: bold; text-align: center; letter-spacing: .08em; text-transform: uppercase; }

        .sign { margin-top: 14mm; }
        .sign td { width: 50%; font-size: 8px; color: #5f6770; padding-top: 3px; }
        .sign .r { text-align: right; }
        .sign .rule { border-top: 1px solid #1f2328; width: 45%; }

        .foot { margin-top: 5px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
@php
    $money = fn ($v) => number_format((float) $v, 2);
    $principal = $receipt->principalAmount();
@endphp

@foreach ([__('School copy'), __('Parent copy')] as $copy)
    <div class="copy">
        <div class="school">
            <div class="name">{{ $school?->name }}</div>
            @foreach ($letterhead as $line)
                <div class="line">{{ $line }}</div>
            @endforeach
        </div>

        <div class="band">
            {{ __('Fee receipt') }}
            <span class="for">{{ $copy }}</span>
        </div>

        <table class="meta">
            <tr>
                <td class="k">{{ __('Receipt no.') }}</td>
                <td class="v">{{ $receipt->receipt_no }}</td>
                <td class="k">{{ __('Date') }}</td>
                <td class="v">{{ $receipt->receipt_date->format('d M Y') }}</td>
            </tr>
            <tr>
                <td class="k">{{ __('Student') }}</td>
                <td class="v">{{ $receipt->student?->fullName() }}</td>
                <td class="k">{{ __('Admission no.') }}</td>
                <td class="v">{{ $receipt->student?->admission_no }}</td>
            </tr>
            <tr>
                <td class="k">{{ __('Mode') }}</td>
                <td class="v">
                    {{ $receipt->mode?->name }}
                    @if ($receipt->instrument_no)
                        — {{ $receipt->instrument_no }}
                    @endif
                    @if ($receipt->bank_name)
                        ({{ $receipt->bank_name }})
                    @endif
                </td>
                <td class="k">{{ __('Session') }}</td>
                <td class="v">{{ $receipt->academicSession?->name }}</td>
            </tr>
        </table>

        <table class="grid">
            <thead>
                <tr>
                    <th style="width:6%">#</th>
                    <th>{{ __('Particulars') }}</th>
                    <th style="width:16%">{{ __('Due date') }}</th>
                    <th class="n" style="width:16%">{{ __('Fee') }}</th>
                    <th class="n" style="width:14%">{{ __('Fine') }}</th>
                    <th class="n" style="width:16%">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($receipt->lines as $line)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td>
                            {{ $line->head_name }}
                            @if ($line->instalment_seq)
                                — {{ __('instalment :n', ['n' => $line->instalment_seq]) }}
                            @endif
                        </td>
                        <td>{{ $line->due_date?->format('d M Y') ?? '—' }}</td>
                        <td class="n">{{ $money($line->principal_amount) }}</td>
                        <td class="n">{{ (float) $line->fine_amount > 0 ? $money($line->fine_amount) : '—' }}</td>
                        <td class="n">{{ $money($line->total()) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6">{{ __('Advance payment — no instalment was due.') }}</td>
                    </tr>
                @endforelse

                @if ((float) $receipt->advance_amount > 0)
                    <tr>
                        <td>—</td>
                        <td colspan="4">{{ __('Held as advance against the next instalment') }}</td>
                        <td class="n">{{ $money($receipt->advance_amount) }}</td>
                    </tr>
                @endif
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="3">{{ __('Total received') }}</td>
                    <td class="n">{{ $money($principal) }}</td>
                    <td class="n">{{ (float) $receipt->fine_amount > 0 ? $money($receipt->fine_amount) : '—' }}</td>
                    <td class="n">{{ $money($receipt->total_amount) }}</td>
                </tr>
            </tfoot>
        </table>

        <div class="words">
            <span class="k">{{ __('In words') }}</span>
            {{ \App\Support\Fees\Money::words((float) $receipt->total_amount) }}
        </div>

        @if ($receipt->remark)
            <div class="words"><span class="k">{{ __('Remark') }}</span> {{ $receipt->remark }}</div>
        @endif

        @if ($receipt->isCancelled())
            <div class="cancelled">
                {{ __('Cancelled') }} — {{ $receipt->cancel_reason }}
            </div>
        @endif

        <table class="sign">
            <tr>
                <td>
                    <div class="rule"></div>
                    {{ __('Received by') }}{{ $receipt->collectedBy ? ' — '.$receipt->collectedBy->name : '' }}
                </td>
                <td class="r">
                    <div class="rule" style="margin-left:55%"></div>
                    {{ __('Authorised signatory') }}
                </td>
            </tr>
        </table>

        <div class="foot">
            {{ __('Computer-generated receipt. Cheques are subject to realisation.') }}
        </div>
    </div>
@endforeach
</body>
</html>
