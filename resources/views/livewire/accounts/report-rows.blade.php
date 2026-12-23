{{--
    The rows of one account report table (Reports): the whole table on most
    reports, one side of a two-sided one (Balance Sheet, Income &
    Expenditure, Funds Flow). Expects $rows, $columns, $report, $canOpenVoucher
    and $prefix (keeps wire:key apart between the two sides).

    A group name drills into its Group Summary, a ledger name into its
    statement, a voucher number opens the voucher in the day book - each a
    real button or link marked data-drill, so Enter opens it and the arrow
    keys walk between them. A row under a folded group is hidden by Alpine
    (shown()), never removed, so Alt+F1 opens every group at once.
--}}
@php
    use App\Services\Accounts\AccountReportService;
    use App\Services\Accounts\LedgerBalanceService;
    use App\Support\Fees\Money;

    $lineReport = in_array($report, AccountReportService::LINE_REPORTS, true);
    $labels = array_column($columns, 'label');
    // Which cell names the ledger to drill into.
    $drillAt = match (true) {
        $lineReport => array_search(__('Particulars'), $labels, true),
        in_array($report, ['payables', 'receivables'], true) => 2,
        default => 0,
    };
    $voucherAt = array_search(__('Voucher'), $labels, true);
    if ($voucherAt === false) {
        $voucherAt = array_search(__('Ref. no.'), $labels, true);
    }
    // Fee receipts: the student, by voucher.
    $feeStudents = app(\App\Services\Accounts\FeeReceiptStudents::class)->forVouchers(array_column($rows, 'voucher_id'));
    // Indent by depth; listed in full so Tailwind sees each class.
    $indents = ['pl-6', 'pl-10', 'pl-14', 'pl-18', 'pl-22'];
    $drillClass = 'text-left text-ink underline decoration-line underline-offset-4 hover:text-copper-text hover:decoration-copper focus-visible:outline-2 focus-visible:outline-copper';
@endphp

@foreach ($rows as $row)
    @php
        $kind = $row['kind'];
        $depth = (int) ($row['depth'] ?? 0);
        // The older reports carry no depth: a ledger sits one step in under its group.
        $indent = isset($row['depth']) ? $depth : ($kind === 'row' && ! $lineReport && $report !== 'monthly' ? 1 : 0);
        $parents = $row['parents'] ?? [];
        $node = $row['node'] ?? null;
        $groupId = $row['group_id'] ?? null;
        $voucherId = $row['voucher_id'] ?? null;
        $strong = in_array($kind, ['subtotal', 'total', 'heading', 'group'], true);
    @endphp
    <tr id="row-{{ $prefix }}-{{ $loop->index }}" wire:key="r-{{ $prefix }}-{{ $report }}-{{ $loop->index }}"
        @if ($parents !== []) x-show="shown(@js($parents))" x-cloak @endif
        @class([
            'border-b border-line-soft',
            'u-row' => $kind === 'row',
            'bg-surface-tint' => $kind === 'heading',
            'border-t border-t-line bg-surface-sunk' => $kind === 'total',
            'border-t border-t-line-soft' => $kind === 'subtotal',
            'text-ink-muted' => $row['status'] === 'cancelled' || $kind === 'note',
        ])>
        @foreach ($row['cells'] as $i => $cell)
            @php $col = $columns[$i] ?? ['align' => 'left', 'money' => false]; @endphp
            <td @class([
                'px-3 py-2.5 align-top',
                'sticky left-0 z-10' => $i === 0,
                $indents[min($indent, 4)] => $i === 0,
                'bg-surface-raised' => $i === 0 && in_array($kind, ['row', 'subtotal', 'note', 'group'], true),
                'bg-surface-tint' => $i === 0 && $kind === 'heading',
                'bg-surface-sunk' => $i === 0 && $kind === 'total',
                't-num text-right whitespace-nowrap' => $col['align'] === 'right',
                'whitespace-nowrap' => ($i <= 1 && $lineReport) || ($i === 0 && in_array($report, ['monthly', 'columnar', 'cashflow'], true)),
                'font-semibold text-ink' => $strong,
                'italic' => $kind === 'row' && $depth > 0 && ! $lineReport,
                't-overline' => $kind === 'heading' && $i === 0,
            ])>
                @if ($col['money'] ?? false)
                    {{ $cell === null ? '' : Money::rupees((float) $cell) }}
                @elseif ($col['balance'] ?? false)
                    {{-- Tally's way: the amount and its side, "12,500.00 Dr". --}}
                    {{ $cell === null ? '' : LedgerBalanceService::drCr((string) $cell) }}
                @elseif ($i === 0 && $groupId !== null)
                    <span class="inline-flex items-start gap-2">
                        @if ($node !== null)
                            <button type="button" x-on:click="toggle(@js($node))"
                                x-bind:aria-expanded="(detailed || open[@js($node)]) ? 'true' : 'false'"
                                aria-label="{{ __('Show or hide what is under :group', ['group' => $cell]) }}"
                                class="t-num inline-flex size-5 shrink-0 items-center justify-center border border-line text-xs text-ink-muted hover:border-copper hover:text-copper-text focus-visible:outline-2 focus-visible:outline-copper">
                                <span x-text="(detailed || open[@js($node)]) ? '−' : '+'">+</span>
                            </button>
                        @endif
                        <button type="button" data-drill wire:click="drillGroup({{ $groupId }})" class="{{ $drillClass }}"
                            title="{{ __('Open Group Summary of :group', ['group' => $cell]) }}">{{ $cell }}</button>
                    </span>
                @elseif ($row['ledger_id'] !== null && $kind === 'row' && $i === $drillAt && $cell !== null)
                    <button type="button" data-drill wire:click="drill({{ $row['ledger_id'] }})" class="{{ $drillClass }}"
                        title="{{ __('Open Ledger Vouchers of :ledger', ['ledger' => $cell]) }}">{{ $cell }}</button>
                @elseif ($voucherId !== null && $canOpenVoucher && $i === $voucherAt && $cell !== null)
                    <a href="{{ route('accounts.daybook', ['from' => $row['date'], 'to' => $row['date'], 'open' => $voucherId]) }}" wire:navigate data-drill
                        class="{{ $drillClass }}" title="{{ __('Open voucher :number', ['number' => $cell]) }}">{{ $cell }}</a>
                @else
                    {{ $cell }}
                    @if ($i === 0 && ($row['note'] ?? null) !== null)
                        <span class="block text-sm font-normal text-ink-muted">{{ $row['note'] }}</span>
                    @endif
                    @if ($i === 1 && $row['status'] === 'cancelled')
                        <span class="sr-only">{{ __('cancelled') }}</span>
                    @endif
                @endif
                @if ($voucherId !== null && $i === $voucherAt)
                    <x-fee-student-badge :student="$feeStudents[$voucherId] ?? null" />
                @endif
            </td>
        @endforeach
    </tr>
@endforeach
