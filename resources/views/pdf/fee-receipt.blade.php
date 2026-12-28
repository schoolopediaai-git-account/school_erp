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
        /* Nothing on the receipt is smaller than 15px (owner, 2026-11-05). */
        @page { margin: 8mm 10mm; }
        * { box-sizing: border-box; }
        /* 0.9: Noto Sans brings tall lines of its own; more, and two copies of four fees do not fit one A4. */
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 15px; line-height: 0.9; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        /* One copy to each half of the page, the cut line between them. A long
           receipt keeps its copy whole and takes a page each. */
        .copy { min-height: 136mm; page-break-inside: avoid; }
        .copy + .copy { border-top: 1px dashed #9aa0a6; margin-top: 2mm; padding-top: 3mm; }

        .school { text-align: center; }
        .school .name { font-size: 20px; font-weight: bold; }
        .school .line { color: #4a5159; }

        .band { margin-top: 3px; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; }
        .band td { padding: 2px 0; }
        .band .title { width: 50%; text-align: center; font-size: 16px; font-weight: bold; text-transform: uppercase; }
        .band .for { width: 25%; text-align: right; color: #4a5159; }

        .meta { margin-top: 3px; }
        .meta td { padding: 1px 0; vertical-align: top; }
        .meta .k { width: 18%; color: #4a5159; }
        .meta .v { width: 32%; font-weight: bold; }

        .grid { margin-top: 3px; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 2px 6px; }
        .grid th { background: #f1ede8; text-align: left; }
        .grid .n { text-align: right; white-space: nowrap; }
        .grid tfoot td { background: #faf8f5; font-weight: bold; }

        .words { margin-top: 3px; }
        .words .k { color: #4a5159; }

        .cancelled { margin-top: 3px; padding: 2px 6px; border: 1px solid #b3261e; color: #b3261e; font-weight: bold; text-align: center; }

        .sign { margin-top: 9mm; }
        .sign td { width: 50%; padding-top: 2px; color: #4a5159; }
        .sign .r { text-align: right; }
        .sign .rule { border-top: 1px solid #1f2328; width: 50%; }

        .foot { margin-top: 2px; color: #4a5159; }
    </style>
</head>
<body>
@php
    $money = fn ($v) => number_format((float) $v, 2);
    $principal = $receipt->principalAmount();
@endphp

@foreach ([__('School copy'), __('Parent copy')] as $copy)
    <div class="copy">
        {{-- The school's print header image when it has one (and the company has no letterhead of its own), else the header made from the details. --}}
        @if (! empty($letterheadImage))
            @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => 190, 'max' => 22, 'fit' => true, 'alt' => $letterheadName ?? $school?->name])
        @else
            <div class="school">
                {{-- The student's company's own letterhead when it has one, else the school's (multi-company plan §5.2). --}}
                @if (! empty($letterheadLogo))<img src="{{ $letterheadLogo }}" alt="" style="float: left; max-height: 44px; max-width: 60px;">@endif
                <div class="name">{{ $letterheadName ?? $school?->name }}</div>
                @foreach ($letterhead as $line)
                    <div class="line">{{ $line }}</div>
                @endforeach
            </div>
        @endif

        <table class="band">
            <tr>
                <td style="width:25%"></td>
                <td class="title">{{ __('Fee receipt') }}</td>
                <td class="for">{{ $copy }}</td>
            </tr>
        </table>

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
            {{-- The father under the student, else the mother, labelled as the
                 Relationship list names them (Student::printedParent). --}}
            @php $parent = $receipt->student?->printedParent() ?? ['label' => '', 'name' => '—']; @endphp
            <tr>
                <td class="k">{{ $parent['label'] }}</td>
                <td class="v">{{ $parent['name'] }}</td>
                <td class="k">{{ __('Session') }}</td>
                <td class="v">{{ $receipt->academicSession?->name }}</td>
            </tr>
            <tr>
                <td class="k">{{ __('Mode') }}</td>
                <td class="v" colspan="3">
                    {{ $receipt->mode?->name }}
                    @if ($receipt->instrument_no)
                        — {{ $receipt->instrument_no }}
                    @endif
                    @if ($receipt->bank)
                        ({{ $receipt->bank->name }})
                    @endif
                </td>
            </tr>
            {{-- The school's account it was paid into is kept on the receipt
                 for Accounts, but never printed (owner, 2026-11-17). --}}
        </table>

        <table class="grid">
            <thead>
                <tr>
                    <th style="width:5%">#</th>
                    <th>{{ __('Particulars') }}</th>
                    <th style="width:17%">{{ __('Due date') }}</th>
                    <th class="n" style="width:15%">{{ __('Fee') }}</th>
                    <th class="n" style="width:13%">{{ __('Fine') }}</th>
                    <th class="n" style="width:15%">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($receipt->lines as $line)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td>
                            {{ $line->head_name }}
                            {{-- A month of a quarter paid month by month is named by its
                                 month; a fee charged once by its plan ("One time"). --}}
                            @if ($line->demand?->isSplitPart() || $line->demand?->isOneTimeFee())
                                — {{ $line->demand->instalmentLabel() }}
                            @elseif ($line->instalment_seq)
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

        {{-- What was taken off these fees before they were paid: a rule's
             concession by name, one given at the counter with its reason. --}}
        @if (($concession['total'] ?? 0) > 0)
            <div class="words"><span class="k">{{ __('Concession on these fees') }}</span> {{ implode('; ', $concession['parts']) }}</div>
        @endif

        {{-- No remark, part-paid balance or next instalment on the print
             (owner, 2026-11-21). --}}

        @if ($receipt->isCancelled())
            <div class="cancelled">
                {{ __('Cancelled') }} — {{ $receipt->cancel_reason }}
            </div>
        @endif

        <table class="sign">
            <tr>
                <td>
                    <div class="rule"></div>
                    {{ __('Received by') }}
                </td>
                <td class="r">
                    <div class="rule" style="margin-left:50%"></div>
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
