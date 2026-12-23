{{--
    One instalment on one page (owner, 2026-11-17): what it is for, what was
    charged, given off and paid on it, every payment with its receipt, and
    what is still owed. Printed from the instalment's row in the receipt list
    on Collect fees and on the student's fee record. Cancelled receipts are
    left out. Nothing smaller than 15px, as on the receipt.

    $demand    the bill line
    $line      FeeCalculationService::sheet() line for it (as of today)
    $payments  its receipt lines on issued receipts, oldest first
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ __('Instalment statement') }}</title>
    <style>
        @page { margin: 10mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 15px; line-height: 1.25; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        .school { text-align: center; }
        .school .name { font-size: 20px; font-weight: bold; }
        .school .line { color: #4a5159; }

        .band { margin-top: 4px; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 16px; font-weight: bold; text-transform: uppercase; padding: 3px 0; }

        .meta { margin-top: 6px; }
        .meta td { padding: 2px 0; vertical-align: top; }
        .meta .k { width: 18%; color: #4a5159; }
        .meta .v { width: 32%; font-weight: bold; }

        h2 { font-size: 16px; margin: 12px 0 4px; }

        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 3px 6px; }
        .grid th { background: #f1ede8; text-align: left; }
        .grid .n { text-align: right; white-space: nowrap; }
        .grid tfoot td { background: #faf8f5; font-weight: bold; }

        .owed td { padding: 3px 6px; border-bottom: 1px solid #e3e0da; }
        .owed .k { color: #4a5159; }
        .owed .n { text-align: right; white-space: nowrap; }
        .owed .total td { border-top: 1px solid #1f2328; border-bottom: none; font-weight: bold; }

        .foot { margin-top: 10px; color: #4a5159; }
    </style>
</head>
<body>
@php
    $money = fn ($v) => number_format((float) $v, 2);
    $student = $demand->student;
    $fee = trim(($line['head'] ?? '').' — '.($line['label'] ?? ''), ' —');
    $finePaid = (float) ($line['fine_paid'] ?? 0);
    $fineWaived = (float) ($line['fine_waived'] ?? 0);
    $otherRelief = max(0.0, (float) $line['relief'] - $fineWaived);
    $paidFee = $payments->sum(fn ($p) => (float) $p->principal_amount);
    $paidFine = $payments->sum(fn ($p) => (float) $p->fine_amount);
@endphp

{{-- The school's print header image when it has one (and the company has no letterhead of its own), else the header made from the details. --}}
@if (! empty($letterheadImage))
    @include('pdf.partials.header-image', ['image' => $letterheadImage, 'width' => 186, 'max' => 30, 'alt' => $letterheadName ?? $school?->name])
@else
    <div class="school">
        {{-- The student's company's own letterhead when it has one, else the school's (multi-company plan §5.2). --}}
        @if (! empty($letterheadLogo))<img src="{{ $letterheadLogo }}" alt="" style="float: left; max-height: 44px; max-width: 60px;">@endif
        <div class="name">{{ $letterheadName ?? $school?->name }}</div>
        @foreach ($letterhead as $l)
            <div class="line">{{ $l }}</div>
        @endforeach
    </div>
@endif

<div class="band">{{ __('Instalment statement') }}</div>

<table class="meta">
    <tr>
        <td class="k">{{ __('Student') }}</td>
        <td class="v">{{ $student?->fullName() }}</td>
        <td class="k">{{ __('Admission no.') }}</td>
        <td class="v">{{ $student?->admission_no }}</td>
    </tr>
    {{-- The father under the student, else the mother, labelled as the
         Relationship list names them (Student::printedParent), as on the receipt. --}}
    @php $parent = $student?->printedParent() ?? ['label' => '', 'name' => '—']; @endphp
    <tr>
        <td class="k">{{ $parent['label'] }}</td>
        <td class="v" colspan="3">{{ $parent['name'] }}</td>
    </tr>
    <tr>
        <td class="k">{{ __('Fee') }}</td>
        <td class="v">{{ $fee }}</td>
        <td class="k">{{ __('Due date') }}</td>
        <td class="v">{{ $demand->due_date?->format('d M Y') ?? '—' }}</td>
    </tr>
    <tr>
        <td class="k">{{ __('Session') }}</td>
        <td class="v">{{ $demand->academicSession?->name }}</td>
        <td class="k">{{ __('Printed on') }}</td>
        <td class="v">{{ now()->format('d M Y') }}</td>
    </tr>
</table>

<h2>{{ __('What is owed on it') }}</h2>
<table class="owed">
    <tr><td class="k">{{ __('Fee') }}</td><td class="n">{{ $money($line['gross']) }}</td></tr>
    @if ((float) $line['concession'] > 0)
        <tr><td class="k">{{ __('Less concession') }}</td><td class="n">− {{ $money($line['concession']) }}</td></tr>
    @endif
    @if ((float) ($line['rte'] ?? 0) > 0)
        <tr><td class="k">{{ __('Paid by govt (RTE)') }}</td><td class="n">− {{ $money($line['rte']) }}</td></tr>
    @endif
    @if ((float) $line['fine'] > 0)
        <tr><td class="k">{{ __('Late fee') }}</td><td class="n">+ {{ $money($line['fine']) }}</td></tr>
    @endif
    @if ($fineWaived > 0.004)
        <tr><td class="k">{{ __('Late fee waived') }}</td><td class="n">− {{ $money($fineWaived) }}</td></tr>
    @endif
    @if ($otherRelief > 0.004)
        <tr><td class="k">{{ __('Other waivers and corrections') }}</td><td class="n">− {{ $money($otherRelief) }}</td></tr>
    @endif
    <tr><td class="k">{{ __('Paid so far') }}</td><td class="n">− {{ $money($line['paid']) }}</td></tr>
    <tr class="total"><td>{{ __('Still due') }}</td><td class="n">{{ $money($line['balance']) }}</td></tr>
</table>

<h2>{{ __('Payments') }}</h2>
<table class="grid">
    <thead>
        <tr>
            <th style="width:5%">#</th>
            <th>{{ __('Receipt no.') }}</th>
            <th style="width:17%">{{ __('Date') }}</th>
            <th style="width:13%">{{ __('Mode') }}</th>
            <th class="n" style="width:15%">{{ __('Fee') }}</th>
            <th class="n" style="width:13%">{{ __('Late fee') }}</th>
            <th class="n" style="width:15%">{{ __('Amount') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($payments as $p)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>{{ $p->receipt->receipt_no }}</td>
                <td>{{ $p->receipt->receipt_date->format('d M Y') }}</td>
                <td>{{ $p->receipt->mode?->name }}</td>
                <td class="n">{{ $money($p->principal_amount) }}</td>
                <td class="n">{{ (float) $p->fine_amount > 0 ? $money($p->fine_amount) : '—' }}</td>
                <td class="n">{{ $money($p->total()) }}</td>
            </tr>
        @empty
            <tr><td colspan="7">{{ __('Nothing paid on it yet.') }}</td></tr>
        @endforelse
    </tbody>
    @if ($payments->isNotEmpty())
        <tfoot>
            <tr>
                <td colspan="4">{{ __('Total paid') }}</td>
                <td class="n">{{ $money($paidFee) }}</td>
                <td class="n">{{ $paidFine > 0 ? $money($paidFine) : '—' }}</td>
                <td class="n">{{ $money($paidFee + $paidFine) }}</td>
            </tr>
        </tfoot>
    @endif
</table>

<div class="foot">{{ __('Computer-generated statement. Cheques are subject to realisation.') }}</div>
</body>
</html>
