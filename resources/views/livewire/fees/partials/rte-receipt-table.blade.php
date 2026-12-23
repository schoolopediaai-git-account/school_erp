{{--
 | RTE claims -> Receipts: receipts on RTE fee income from Accounts
 | (RteReceiptQuery). The voucher number prints the voucher for somebody with
 | accounts.view; anybody else reads it as plain text.
 |
 | $list: list<array{voucher_id, number, date, amount, narration}>
 | $canVoucher: bool    $key: a wire:key prefix
--}}
@php use App\Support\Fees\Money; @endphp

<div class="overflow-x-auto">
    <table class="w-full min-w-[36rem] border-collapse text-body" data-stack data-pin="1" dusk="rte-receipts-{{ $key }}">
        <thead>
            <tr class="border-b border-line bg-surface-sunk text-left">
                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Voucher no.') }}</th>
                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Date') }}</th>
                <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                <th class="t-overline px-3 py-3 text-ink-muted">{{ __('Narration') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($list as $receipt)
                <tr class="border-b border-line-soft last:border-0" wire:key="{{ $key }}-{{ $receipt['voucher_id'] }}-{{ $loop->index }}">
                    <td class="t-num px-3 py-3 font-medium whitespace-nowrap text-ink" data-cell="identity">
                        @if ($canVoucher)
                            <a href="{{ route('accounts.voucher.print', $receipt['voucher_id']) }}" target="_blank" rel="noopener" class="text-copper-text underline underline-offset-4" dusk="rte-voucher-{{ $receipt['voucher_id'] }}">{{ $receipt['number'] }}</a>
                        @else
                            {{ $receipt['number'] }}
                        @endif
                    </td>
                    <td class="t-num px-3 py-3 whitespace-nowrap" data-label="{{ __('Date') }}">{{ \Illuminate\Support\Carbon::parse($receipt['date'])->format('d M Y') }}</td>
                    <td class="t-num px-3 py-3 text-right whitespace-nowrap" data-label="{{ __('Amount') }}">{{ Money::group((float) $receipt['amount']) }}</td>
                    <td class="px-3 py-3 text-sm text-ink-soft" data-label="{{ __('Narration') }}">{{ $receipt['narration'] ?: '—' }}</td>
                </tr>
            @endforeach
        </tbody>
        @if (count($list) > 1)
            <tfoot class="hidden md:table-footer-group">
                <tr class="border-t border-line bg-surface-sunk font-medium text-ink">
                    <td colspan="2" class="t-overline px-3 py-3 text-ink-muted">{{ __('Total') }}</td>
                    <td class="t-num px-3 py-3 text-right">{{ Money::group(array_sum(array_map(fn ($r) => (float) $r['amount'], $list))) }}</td>
                    <td></td>
                </tr>
            </tfoot>
        @endif
    </table>
</div>
