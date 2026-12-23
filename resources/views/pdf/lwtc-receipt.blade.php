{{--
    Receipt for money received from an LWTC (Left Without TC) student. Same
    look as the fee receipt (pdf/fee-receipt): two copies on one page, the
    school's and the parent's. Everything is read from the stored receipt.
    A cancelled receipt prints with CANCELLED across it and the reason.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Receipt :no', ['no' => $receipt->receipt_no]) }}</title>
    <style>
        @page { margin: 10mm 10mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 9px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        .copy { position: relative; padding-bottom: 6mm; }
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
        .watermark { position: absolute; top: 34mm; left: 0; width: 100%; text-align: center; font-size: 54px; font-weight: bold; letter-spacing: .2em; color: #b3261e; opacity: .14; transform: rotate(-14deg); }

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
    // The school's own clock, as typed at the counter - not converted.
    $at = $receipt->received_at;
    $row = $receipt->lwtcStudent;
@endphp

@foreach ([__('School copy'), __('Parent copy')] as $copy)
    <div class="copy">
        @if ($receipt->isCancelled())
            <div class="watermark">{{ __('CANCELLED') }}</div>
        @endif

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

        <div class="band">
            {{ __('Fee receipt (LWTC)') }}
            <span class="for">{{ $copy }}</span>
        </div>

        <table class="meta">
            <tr>
                <td class="k">{{ __('Receipt no.') }}</td>
                <td class="v">{{ $receipt->receipt_no }}</td>
                <td class="k">{{ __('Date and time') }}</td>
                <td class="v">{{ $at?->format('d M Y, h:i A') }}</td>
            </tr>
            <tr>
                <td class="k">{{ __('Student') }}</td>
                <td class="v">{{ $student?->fullName() }}</td>
                <td class="k">{{ __('Admission no.') }}</td>
                <td class="v">{{ $student?->admission_no }}</td>
            </tr>
            <tr>
                <td class="k">{{ __('Class') }}</td>
                <td class="v">{{ $classLabel ?? '—' }}</td>
                <td class="k">{{ __('Father') }}</td>
                <td class="v">{{ $father ?? '—' }}</td>
            </tr>
            <tr>
                <td class="k">{{ __('Mode') }}</td>
                <td class="v">
                    {{ $modeLabel }}
                    @if ($receipt->reference)
                        — {{ $receipt->reference }}
                    @endif
                </td>
                <td class="k">{{ __('Received by') }}</td>
                <td class="v">{{ $receipt->receivedBy?->name ?? '—' }}</td>
            </tr>
        </table>

        <table class="grid">
            <thead>
                <tr>
                    <th>{{ __('Particulars') }}</th>
                    <th class="n" style="width:22%">{{ __('Amount') }}</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>{{ __('Fees received from a student who left without a TC') }}</td>
                    <td class="n">{{ $money($receipt->amount) }}</td>
                </tr>
            </tbody>
            <tfoot>
                <tr>
                    <td>{{ __('Total received') }}</td>
                    <td class="n">{{ $money($receipt->amount) }}</td>
                </tr>
            </tfoot>
        </table>

        <div class="words">
            <span class="k">{{ __('In words') }}</span>
            {{ \App\Support\Fees\Money::words((float) $receipt->amount) }}
        </div>

        @if ($row && ! $receipt->isCancelled())
            <div class="words">
                <span class="k">{{ __('As on today') }}</span>
                {{ __('Due :due · Received :received · Balance :balance', [
                    'due' => $money($row->due_amount),
                    'received' => $money($row->received()),
                    'balance' => $money($row->balance()),
                ]) }}
            </div>
        @endif

        @if ($receipt->note)
            <div class="words"><span class="k">{{ __('Note') }}</span> {{ $receipt->note }}</div>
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
                    {{ __('Received by') }}{{ $receipt->receivedBy ? ' — '.$receipt->receivedBy->name : '' }}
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
