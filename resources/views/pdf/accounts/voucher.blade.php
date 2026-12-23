{{--
    Printed voucher (M10-26). The school's letterhead, the number and date,
    every Dr/Cr line, the amount in words, and three signature boxes. Read
    from the stored lines only - a voucher never changes once posted, so a
    reprint is the original. Same print styling as the fee receipt.
--}}
@php
    use App\Support\Fees\Money;

    $money = fn ($v) => Money::group((float) $v);
    // Tally's title: "Receipt Voucher", "Debit Note" (Voucher::LABELS, M10-64).
    $titles = [
        'RV' => __('Receipt Voucher'), 'PV' => __('Payment Voucher'), 'CV' => __('Contra Voucher'),
        'JV' => __('Journal Voucher'), 'PU' => __('Purchase Voucher'), 'SV' => __('Sales Voucher'),
        'DN' => __('Debit Note'), 'CN' => __('Credit Note'),
    ];
    $debit = $voucher->lines->sum(fn ($l) => (float) $l->debit_amount);
    $credit = $voucher->lines->sum(fn ($l) => (float) $l->credit_amount);
    $stamp = match ($voucher->status) {
        'cancelled' => __('Cancelled'),
        'pending' => __('Waiting for approval - not posted'),
        'rejected' => __('Rejected - not posted'),
        default => null,
    };
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Voucher :no', ['no' => $voucher->number]) }}</title>
    <style>
        @page { margin: 12mm 12mm; }
        * { box-sizing: border-box; }
        body { font-family: 'Noto Sans', 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #1f2328; }
        table { width: 100%; border-collapse: collapse; }

        .school { text-align: center; }
        .school .name { font-size: 15px; font-weight: bold; letter-spacing: .02em; }
        .school .line { font-size: 8px; color: #5f6770; margin-top: 1px; }

        .band { margin-top: 6px; padding: 4px 0; border-top: 1px solid #1f2328; border-bottom: 1px solid #1f2328; text-align: center; font-size: 10.5px; font-weight: bold; text-transform: uppercase; letter-spacing: .10em; }

        .meta { margin-top: 8px; }
        .meta td { padding: 2px 0; vertical-align: top; }
        .meta .k { width: 18%; font-size: 7.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }
        .meta .v { width: 32%; font-weight: bold; }

        .grid { margin-top: 10px; }
        .grid th, .grid td { border: 1px solid #b9bdc3; padding: 5px 6px; }
        .grid th { background: #f1ede8; font-size: 7.5px; text-transform: uppercase; letter-spacing: .04em; text-align: left; }
        .grid .n { text-align: right; }
        .grid tfoot td { background: #faf8f5; font-weight: bold; }

        .words { margin-top: 8px; font-size: 9px; }
        .words .k, .narr .k { font-size: 7.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }
        .narr { margin-top: 6px; }

        .stamp { margin-top: 10px; padding: 5px 6px; border: 1px solid #b3261e; color: #b3261e; font-weight: bold; text-align: center; letter-spacing: .08em; text-transform: uppercase; }

        .sign { margin-top: 22mm; }
        .sign td { width: 33.33%; padding: 0 6px; font-size: 8px; color: #5f6770; text-align: center; vertical-align: top; }
        .sign .rule { border-top: 1px solid #1f2328; padding-top: 3px; }

        .foot { margin-top: 8px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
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

    <div class="band">{{ $titles[$voucher->type] ?? __('Voucher') }}</div>

    <table class="meta">
        <tr>
            <td class="k">{{ __('Voucher No.') }}</td>
            <td class="v">{{ $voucher->number }}</td>
            <td class="k">{{ __('Date') }}</td>
            <td class="v">{{ $voucher->voucher_date->format('d/m/Y') }}</td>
        </tr>
        @if ($voucher->party)
            <tr>
                <td class="k">{{ __('Party') }}</td>
                <td class="v" colspan="3">{{ $voucher->party->name }}</td>
            </tr>
        @endif
        @if ($voucher->reverses)
            <tr>
                <td class="k">{{ __('Reverses') }}</td>
                <td class="v" colspan="3">{{ $voucher->reverses->number }}</td>
            </tr>
        @endif
    </table>

    <table class="grid">
        <thead>
            <tr>
                <th style="width:6%">#</th>
                <th>{{ __('Particulars') }}</th>
                <th class="n" style="width:20%">{{ __('Debit (₹)') }}</th>
                <th class="n" style="width:20%">{{ __('Credit (₹)') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($voucher->lines as $line)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>
                        {{ $line->ledger?->name }}
                        @if ($line->narration)
                            <div style="font-size: 8px; color: #5f6770;">{{ $line->narration }}</div>
                        @endif
                    </td>
                    <td class="n">{{ (float) $line->debit_amount > 0 ? $money($line->debit_amount) : '' }}</td>
                    <td class="n">{{ (float) $line->credit_amount > 0 ? $money($line->credit_amount) : '' }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="2">{{ __('Total') }}</td>
                <td class="n">{{ $money($debit) }}</td>
                <td class="n">{{ $money($credit) }}</td>
            </tr>
        </tfoot>
    </table>

    <div class="words">
        <span class="k">{{ __('Amount in words') }}</span><br>
        {{ Money::words((float) $voucher->total_amount) }}
    </div>

    @if ($voucher->narration)
        <div class="narr">
            <span class="k">{{ __('Narration') }}</span><br>
            {{ $voucher->narration }}
        </div>
    @endif

    @if ($stamp)
        <div class="stamp">
            {{ $stamp }}
            @if ($voucher->status === 'cancelled' && $voucher->cancel_reason)
                — {{ $voucher->cancel_reason }}
                @if ($voucher->reversal)
                    ({{ __('reversed by :no', ['no' => $voucher->reversal->number]) }})
                @endif
            @endif
        </div>
    @endif

    <table class="sign">
        <tr>
            <td>
                <div style="height: 4mm;">{{ $voucher->creator?->name }}</div>
                <div class="rule">{{ __('Prepared by') }}</div>
            </td>
            <td>
                <div style="height: 4mm;">{{ $voucher->approver?->name }}</div>
                <div class="rule">{{ __('Approved by') }}</div>
            </td>
            <td>
                <div style="height: 4mm;"></div>
                <div class="rule">{{ __('Receiver') }}</div>
            </td>
        </tr>
    </table>

    <div class="foot">{{ __('Printed :at', ['at' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
