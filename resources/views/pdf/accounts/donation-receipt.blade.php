{{--
    Printed donation receipt (M10-27). The school's letterhead, the receipt
    number and date, the donor, the amount in figures and words, how it was
    received, and - when the donation was given one - the 80G statement with
    the school's registration number as typed on the form. Read from the
    stored rows only, so a reprint is the original. Same print styling as the
    voucher.
--}}
@php
    use App\Support\Fees\Money;

    $money = fn ($v) => Money::group((float) $v);
    $through = $voucher?->lines->first(fn ($l) => (float) $l->debit_amount > 0)?->ledger;
    $credit = $voucher?->lines->first(fn ($l) => (float) $l->credit_amount > 0)?->ledger;
    $stamp = match ($voucher?->status) {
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
    <title>{{ __('Donation receipt :no', ['no' => $donation->receipt_no]) }}</title>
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
        .meta td { padding: 3px 0; vertical-align: top; }
        .meta .k { width: 20%; font-size: 7.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }
        .meta .v { width: 30%; font-weight: bold; }

        .amount { margin-top: 10px; border: 1px solid #b9bdc3; padding: 8px; }
        .amount .fig { font-size: 16px; font-weight: bold; }
        .amount .k { font-size: 7.5px; color: #5f6770; text-transform: uppercase; letter-spacing: .05em; }

        .g80 { margin-top: 10px; padding: 7px 8px; border: 1px solid #1f2328; background: #faf8f5; font-size: 9px; line-height: 1.5; }
        .g80 .t { font-size: 8px; font-weight: bold; text-transform: uppercase; letter-spacing: .06em; margin-bottom: 3px; }

        .stamp { margin-top: 10px; padding: 5px 6px; border: 1px solid #b3261e; color: #b3261e; font-weight: bold; text-align: center; letter-spacing: .08em; text-transform: uppercase; }

        .sign { margin-top: 20mm; }
        .sign td { width: 50%; padding: 0 6px; font-size: 8px; color: #5f6770; text-align: center; vertical-align: top; }
        .sign .rule { border-top: 1px solid #1f2328; padding-top: 3px; }

        .foot { margin-top: 8px; font-size: 7px; color: #8b9096; }
    </style>
</head>
<body>
    {{-- The open company's own letterhead when it has one, else the school's (multi-company plan §5.2). --}}
    @php $heading = \App\Support\Printing\Letterhead::forOpenCompany($school, true); @endphp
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

    <div class="band">{{ $donation->is_80g ? __('Donation receipt - 80G') : __('Donation receipt') }}</div>

    <table class="meta">
        <tr>
            <td class="k">{{ __('Receipt no.') }}</td>
            <td class="v">{{ $donation->receipt_no }}</td>
            <td class="k">{{ __('Date') }}</td>
            <td class="v">{{ $voucher?->voucher_date->format('d/m/Y') }}</td>
        </tr>
        <tr>
            <td class="k">{{ __('Received from') }}</td>
            <td class="v" colspan="3">{{ $donation->donor_name }}</td>
        </tr>
        @if ($donation->donor_address)
            <tr>
                <td class="k">{{ __('Address') }}</td>
                <td colspan="3">{{ $donation->donor_address }}</td>
            </tr>
        @endif
        @if ($donation->donor_pan)
            <tr>
                <td class="k">{{ __('Donor’s PAN') }}</td>
                <td class="v" colspan="3">{{ $donation->donor_pan }}</td>
            </tr>
        @endif
        <tr>
            <td class="k">{{ __('Towards') }}</td>
            <td colspan="3">{{ $donation->purpose ?: $credit?->name }}</td>
        </tr>
        <tr>
            <td class="k">{{ __('Received in') }}</td>
            <td>{{ $through?->name }}</td>
            <td class="k">{{ __('Voucher No.') }}</td>
            <td>{{ $voucher?->number }}</td>
        </tr>
    </table>

    <div class="amount">
        <span class="k">{{ __('Amount') }}</span>
        <div class="fig">₹ {{ $money($voucher?->total_amount ?? 0) }}</div>
        <span class="k">{{ __('In words') }}</span><br>
        {{ Money::words((float) ($voucher?->total_amount ?? 0)) }}
    </div>

    @if ($donation->is_80g)
        <div class="g80">
            <div class="t">{{ __('Section 80G of the Income-tax Act, 1961') }}</div>
            {{ __('This donation is eligible for deduction under section 80G of the Income-tax Act, 1961. The school is registered under section 80G vide registration no. :reg.', ['reg' => $donation->registration_80g ?: '—']) }}
            {{ __('The donation is voluntary and no goods or services were given in return.') }}
        </div>
    @endif

    @if ($stamp)
        <div class="stamp">
            {{ $stamp }}
            @if ($voucher?->status === 'cancelled' && $voucher->cancel_reason)
                — {{ $voucher->cancel_reason }}
            @endif
        </div>
    @endif

    <table class="sign">
        <tr>
            <td>
                <div style="height: 4mm;">{{ $donation->creator?->name }}</div>
                <div class="rule">{{ __('Received by') }}</div>
            </td>
            <td>
                <div style="height: 4mm;"></div>
                <div class="rule">{{ __('Authorised signatory') }}</div>
            </td>
        </tr>
    </table>

    <div class="foot">{{ __('Printed :at', ['at' => now()->timezone('Asia/Kolkata')->format('d/m/Y H:i')]) }}</div>
</body>
</html>
