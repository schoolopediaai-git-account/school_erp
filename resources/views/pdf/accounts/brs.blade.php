{{--
    Bank Reconciliation Statement as a PDF (M10-23). Drawn from
    BankReconciliationService::brs(), the same figures the screen shows.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Bank Reconciliation Statement') }}</title>
    <style>
        @page { margin: 12mm 12mm 14mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 9px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }
        .school { text-align: center; }
        .school .name { font-size: 14px; font-weight: bold; }
        .school .line { font-size: 7.5px; color: #5f6770; margin-top: 1px; }
        .band { margin-top: 6px; padding: 4px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 10px; font-weight: bold; text-transform: uppercase; letter-spacing: .08em; }
        .period { text-align: center; font-size: 8.5px; color: #5f6770; margin-top: 3px; }
        .grid { margin-top: 10px; }
        .grid td { padding: 4px 4px; border-bottom: 1px solid #e6e2dc; vertical-align: top; }
        .grid .r { text-align: right; white-space: nowrap; }
        .grid tr.head td { font-weight: bold; background: #faf8f5; }
        .grid tr.item td.first { padding-left: 14px; color: #3d434a; }
        .grid tr.total td { font-weight: bold; border-top: 1px solid #1f2328; border-bottom: 2px solid #1f2328; background: #faf8f5; }
        .result { margin-top: 10px; padding: 6px 8px; border: 1px solid #1f2328; font-weight: bold; }
        .foot { margin-top: 8px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
@php
    $money = fn (?string $v) => $v === null ? '' : (str_starts_with($v, '-') ? '−' : '').\App\Support\Fees\Money::group(abs((float) $v));
    $drcr = fn (string $v) => \App\Services\Accounts\LedgerBalanceService::drCr($v);
    $date = fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y');
    $sections = [
        [__('Less: deposits in the books not yet credited by the bank'), $brs['deposits_not_credited'], $brs['deposits_total'], 'number'],
        [__('Add: payments in the books not yet debited by the bank'), $brs['payments_not_debited'], $brs['payments_total'], 'number'],
        [__('Add: credits on the statement not in the books'), $brs['bank_credits'], $brs['bank_credits_total'], 'description'],
        [__('Less: debits on the statement not in the books'), $brs['bank_debits'], $brs['bank_debits_total'], 'description'],
    ];
@endphp

{{-- The open company's own letterhead when it has one, else the school's (multi-company plan §5.2). --}}
@php $heading = \App\Support\Printing\Letterhead::forOpenCompany($school); @endphp
{{-- The school's print header image (Settings → School details) when it has one, else the header made from the details. --}}
@if ($heading['image'])
    @include('pdf.partials.header-image', ['image' => $heading['image'], 'width' => 186, 'max' => 30, 'alt' => $heading['name']])
@else
    <div class="school">
        @if ($heading['logo'])<img src="{{ $heading['logo'] }}" alt="" style="float: left; max-height: 44px; max-width: 60px;">@endif
        <div class="name">{{ $heading['name'] }}</div>
        @foreach ($heading['lines'] as $line)
            <div class="line">{{ $line }}</div>
        @endforeach
    </div>
@endif

<div class="band">{{ __('Bank Reconciliation Statement') }}</div>
<div class="period">{{ $brs['ledger']->name }}{{ $brs['ledger']->account_no ? ' · '.$brs['ledger']->account_no : '' }} · {{ __('as of :date', ['date' => $date($brs['as_of'])]) }}</div>

<table class="grid">
    <tr class="head">
        <td>{{ __('Balance as per Company Books') }}</td>
        <td class="r">{{ $drcr($brs['books']) }}</td>
    </tr>
    @foreach ($sections as [$title, $rows, $total, $key])
        <tr class="head">
            <td>{{ $title }}</td>
            <td class="r">{{ $money($total) }}</td>
        </tr>
        @foreach ($rows as $row)
            <tr class="item">
                <td class="first">{{ $date($row['date']) }} · {{ $row[$key] ?? '' }}{{ $key === 'number' && ($row['narration'] ?? null) ? ' — '.$row['narration'] : '' }}</td>
                <td class="r">{{ $money($row['amount']) }}</td>
            </tr>
        @endforeach
    @endforeach
    <tr class="total">
        <td>{{ __('Balance as per Bank') }}</td>
        <td class="r">{{ $drcr($brs['per_bank']) }}</td>
    </tr>
</table>

<div class="result">
    @if ($brs['statement_closing'] === null)
        {{ __('Closing balance on the statement: not given.') }}
    @elseif ($brs['agrees'])
        {{ __('Closing balance on the statement: :amount. Agrees.', ['amount' => $money($brs['statement_closing'])]) }}
    @else
        {{ __('Closing balance on the statement: :amount. Differs by :diff.', ['amount' => $money($brs['statement_closing']), 'diff' => $money(ltrim((string) $brs['difference'], '-'))]) }}
    @endif
</div>

<div class="foot">{{ __('Printed :at', ['at' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
