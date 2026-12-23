{{--
    Payslips (M16-05, payroll design §9). One A4 page per payslip; the single
    payslip and the whole month's file are the same view with one or many.

    Everything here comes from PayslipService, which reads the sheet's own
    snapshots - never the salary structure as it stands today - so a reprint
    reads exactly as the payslip handed over that month.

    A draft prints with no number and "DRAFT - not final" across the page; a
    reversed sheet keeps its numbers and says "REVERSED".

    $slips (list of PayslipService::slip()), $letterhead (Letterhead::for()), $title.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        @page { margin: 12mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        .slip { page-break-after: always; }
        .slip.last { page-break-after: auto; }

        .band { margin-top: 4px; padding: 5px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; font-size: 10.5px; font-weight: bold; text-transform: uppercase; letter-spacing: .10em; }
        .band .no { float: right; font-size: 9px; letter-spacing: .04em; }
        .band .no.none { font-weight: normal; color: #5f6770; text-transform: none; }

        .meta { margin-top: 8px; }
        .meta td { padding: 2.5px 0; vertical-align: top; }
        .meta .k { width: 17%; font-size: 7.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; padding-top: 3.5px; }
        .meta .v { width: 33%; font-weight: bold; }

        .days { margin-top: 8px; }
        .days td { border: 1px solid #b9bdc3; padding: 4px 6px; width: 25%; }
        .days .k { display: block; font-size: 7px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }
        .days .v { font-size: 11px; font-weight: bold; }

        .grid { margin-top: 10px; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 4px 6px; }
        .grid th { background: #f1ede8; font-size: 7.5px; text-transform: uppercase; letter-spacing: .04em; text-align: left; }
        .grid .n { text-align: right; white-space: nowrap; }
        .grid .gap { border-top: 0; border-bottom: 0; width: 2%; background: #fff; }
        .grid tfoot td { background: #faf8f5; font-weight: bold; }

        .net { margin-top: 10px; border: 1px solid #1f2328; }
        .net td { padding: 6px 8px; vertical-align: middle; }
        .net .k { font-size: 8px; text-transform: uppercase; letter-spacing: .08em; font-weight: bold; }
        .net .v { font-size: 15px; font-weight: bold; text-align: right; white-space: nowrap; }
        .net .words { border-top: 1px solid #b9bdc3; font-size: 9px; }
        .net .words .k { font-size: 7.5px; color: #5f6770; font-weight: normal; }

        .note { margin-top: 8px; font-size: 8px; color: #5f6770; }
        .stamp { margin-top: 10px; padding: 5px 6px; border: 1px solid #b3261e; color: #b3261e; font-weight: bold; text-align: center; letter-spacing: .08em; text-transform: uppercase; }
        .foot { margin-top: 14px; padding-top: 4px; border-top: 1px solid #d9dce0; font-size: 7.5px; color: #8b9096; }

        .watermark { position: fixed; top: 40%; left: 0; right: 0; text-align: center; font-size: 60px; font-weight: bold; color: #b3261e; opacity: .12; transform: rotate(-30deg); }
    </style>
</head>
<body>
@php
    $rupee = fn (string $v) => '₹ '.$v;
    $watermark = $slips[0]['watermark'] ?? null;
@endphp

@if ($watermark)
    <div class="watermark">{{ $watermark }}</div>
@endif

@foreach ($slips as $slip)
    @php
        $staff = $slip['staff'];
        $rows = max(count($slip['earnings']), count($slip['deductions']), 1);
    @endphp
    <div class="slip {{ $loop->last ? 'last' : '' }}">
        @include('pdf.partials.letterhead', ['letterhead' => $letterhead])

        <div class="band">
            {{ __('Payslip for :month', ['month' => $slip['month']]) }}
            @if ($slip['payslip_no'])
                <span class="no">{{ __('No. :no', ['no' => $slip['payslip_no']]) }}</span>
            @else
                <span class="no none">{{ $slip['numbered'] ? __('Not numbered') : __('Draft — no number') }}</span>
            @endif
        </div>

        <table class="meta">
            <tr>
                <td class="k">{{ __('Name') }}</td>
                <td class="v">{{ $staff['name'] }}</td>
                <td class="k">{{ __('Employee code') }}</td>
                <td class="v">{{ $staff['employee_code'] ?: '—' }}</td>
            </tr>
            <tr>
                <td class="k">{{ __('Designation') }}</td>
                <td class="v">{{ $staff['designation'] ?: '—' }}</td>
                <td class="k">{{ __('Department') }}</td>
                <td class="v">{{ $staff['department'] ?: '—' }}</td>
            </tr>
            <tr>
                <td class="k">{{ __('PF UAN') }}</td>
                <td class="v">{{ $staff['pf_uan'] ?: '—' }}</td>
                <td class="k">{{ __('ESI no.') }}</td>
                <td class="v">{{ $staff['esi_number'] ?: '—' }}</td>
            </tr>
            <tr>
                <td class="k">{{ __('Bank') }}</td>
                <td class="v">{{ $staff['bank_name'] ?: '—' }}</td>
                <td class="k">{{ __('Account no.') }}</td>
                <td class="v">
                    {{ $staff['bank_account'] ?: '—' }}
                    @if ($staff['bank_ifsc'])
                        <span style="font-weight: normal; color: #5f6770;">· {{ $staff['bank_ifsc'] }}</span>
                    @endif
                </td>
            </tr>
        </table>

        <table class="days">
            <tr>
                <td><span class="k">{{ __('Days in month') }}</span><span class="v">{{ $slip['days']['in_month'] }}</span></td>
                <td><span class="k">{{ __('Eligible days') }}</span><span class="v">{{ $slip['days']['eligible'] }}</span></td>
                <td><span class="k">{{ __('Loss of pay days') }}</span><span class="v">{{ $slip['days']['lop'] }}</span></td>
                <td><span class="k">{{ __('Payable days') }}</span><span class="v">{{ $slip['days']['payable'] }}</span></td>
            </tr>
        </table>

        <table class="grid">
            <thead>
                <tr>
                    <th>{{ __('Earnings') }}</th>
                    <th class="n" style="width:15%">{{ __('Full month (₹)') }}</th>
                    <th class="n" style="width:15%">{{ __('Earned (₹)') }}</th>
                    <th class="gap"></th>
                    <th>{{ __('Deductions') }}</th>
                    <th class="n" style="width:15%">{{ __('Amount (₹)') }}</th>
                </tr>
            </thead>
            <tbody>
                @for ($i = 0; $i < $rows; $i++)
                    @php
                        $e = $slip['earnings'][$i] ?? null;
                        $d = $slip['deductions'][$i] ?? null;
                    @endphp
                    <tr>
                        <td>{{ $e['name'] ?? '' }}</td>
                        <td class="n">{{ $e['full'] ?? '' }}</td>
                        <td class="n">{{ $e['amount'] ?? '' }}</td>
                        <td class="gap"></td>
                        <td>{{ $d['name'] ?? ($i === 0 && $slip['deductions'] === [] ? __('No deductions') : '') }}</td>
                        <td class="n">{{ $d['amount'] ?? '' }}</td>
                    </tr>
                @endfor
            </tbody>
            <tfoot>
                <tr>
                    <td>{{ __('Gross') }}</td>
                    <td class="n">{{ $slip['gross_full'] }}</td>
                    <td class="n">{{ $slip['gross_earned'] }}</td>
                    <td class="gap"></td>
                    <td>{{ __('Total deductions') }}</td>
                    <td class="n">{{ $slip['total_deductions'] }}</td>
                </tr>
            </tfoot>
        </table>

        <table class="net">
            <tr>
                <td class="k">{{ __('Net pay') }}</td>
                <td class="v">{{ $rupee($slip['net']) }}</td>
            </tr>
            <tr>
                <td class="words" colspan="2"><span class="k">{{ __('In words') }}</span> {{ $slip['net_words'] }}</td>
            </tr>
        </table>

        @if ($slip['employer_pf'] || $slip['employer_esi'])
            <div class="note">
                {{ __('Paid by the school over and above the salary, not deducted from it:') }}
                @if ($slip['employer_pf'])
                    {{ __('employer PF :amount', ['amount' => $rupee($slip['employer_pf'])]) }}@if ($slip['employer_esi']);@endif
                @endif
                @if ($slip['employer_esi'])
                    {{ __('employer ESI :amount', ['amount' => $rupee($slip['employer_esi'])]) }}
                @endif
            </div>
        @endif

        @if ($slip['held'] ?? null)
            <div class="note">
                @if ($slip['held']['paid_now'] !== '0.00')
                    {{ __('Part payment: :now paid with the sheet, :held held (:reason).', ['now' => $rupee($slip['held']['paid_now']), 'held' => $rupee($slip['held']['held']), 'reason' => $slip['held']['reason']]) }}
                @else
                    {{ __('Salary held: :held (:reason).', ['held' => $rupee($slip['held']['held']), 'reason' => $slip['held']['reason']]) }}
                @endif
                @if ($slip['held']['released_on'])
                    {{ __('Paid on :date.', ['date' => $slip['held']['released_on']]) }}
                @endif
            </div>
        @endif

        @if ($slip['advance_balance'] ?? null)
            <div class="note">{{ __('Advance still to be recovered after this month: :amount', ['amount' => $rupee($slip['advance_balance'])]) }}</div>
        @endif

        @if ($slip['line']->remarks)
            <div class="note">{{ __('Remarks') }}: {{ $slip['line']->remarks }}</div>
        @endif

        @if ($slip['watermark'])
            <div class="stamp">{{ $slip['watermark'] }}</div>
        @endif

        <div class="foot">
            {{ __('This is a computer-generated payslip and does not need a signature.') }}
            {{ __('Printed :at', ['at' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}
        </div>
    </div>
@endforeach
</body>
</html>
