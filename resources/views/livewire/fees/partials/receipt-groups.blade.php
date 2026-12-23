{{--
    A student's receipts by the fee they paid (owner, 2026-11-17): each
    instalment an item with what came in on it, its receipts under it,
    newest first. On Collect fees and on the student's fee record alike
    (FeeReceiptGroupsService).

    $groups      FeeReceiptGroupsService::groups(); each instalment's row has
                 its own Print - the instalment with every payment on it
    $cancelling  true on the fee record: a Cancel button on each receipt not
                 cancelled yet (fees.receipt.cancel), and the reason under a
                 cancelled one
    $refundable  on the fee record: FeeRefundService::refundable() - a tick
                 box on each fully paid instalment not refunded yet, for
                 Refund instalments (fees.refund.instalment, owner 2026-11-19)
    $refunds     FeeRefundService::refundsByDemand() - each refund listed
                 under its instalment, with Cancel refund
--}}
@php
    $cancelling = $cancelling ?? false;
    $refundable = $refundable ?? [];
    $refunds = $refunds ?? [];
    $canRefund = $cancelling && Gate::allows('fees.refund.instalment');
    $refundableCount = collect($refundable)->where('can', true)->count();
    $rupees = fn ($v) => \App\Support\Fees\Money::group((float) $v);
@endphp
@if ($canRefund && $refundableCount > 0)
    {{-- Tick the instalments, then Refund. --}}
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3" dusk="refund-bar">
        <p class="text-sm text-ink-muted">{{ __('To give fees back, tick the paid instalments and press Refund instalments.') }}</p>
        <x-button wire:click="openRefund" wire:loading.attr="disabled" wire:target="openRefund" variant="secondary" size="sm"
            :disabled="count($refundPick ?? []) === 0" dusk="open-refund" data-guide="refund-instalments">
            {{ count($refundPick ?? []) > 0 ? __('Refund instalments (:n)', ['n' => count($refundPick)]) : __('Refund instalments') }}
        </x-button>
    </div>
@endif
<div class="overflow-x-auto">
    <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1">
        <thead>
            <tr class="border-b border-line">
                <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Fee / receipt') }}</th>
                <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Date') }}</th>
                <th class="t-overline px-3 py-3 text-left text-ink-muted">{{ __('Mode') }}</th>
                <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Fee') }}</th>
                <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Late fee') }}</th>
                <th class="t-overline px-3 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                <th class="t-overline px-3 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($groups as $g => $group)
                {{-- The item: the instalment, and what came in on it. --}}
                <tr class="border-b border-line-soft bg-surface-alt" wire:key="rcpt-group-{{ $g }}" dusk="receipt-group-{{ $g }}">
                    @php $refundRow = $group['demand_id'] ? ($refundable[$group['demand_id']] ?? null) : null; @endphp
                    <td data-cell="identity" colspan="3" class="px-3 py-3 text-left">
                        <div class="flex items-start gap-3">
                            @if ($canRefund && ($refundRow['can'] ?? false))
                                <input type="checkbox" value="{{ $group['demand_id'] }}" wire:model.live="refundPick"
                                    class="mt-1 h-4 w-4 shrink-0 accent-copper"
                                    aria-label="{{ __('Refund :fee', ['fee' => $group['what']]) }}" dusk="refund-pick-{{ $group['demand_id'] }}" />
                            @endif
                            <div>
                                <span class="block font-medium text-ink">
                                    {{ $group['what'] }}
                                    @if ($refundRow['refunded'] ?? false)
                                        <span class="t-overline ml-2 text-error" dusk="refunded-{{ $group['demand_id'] }}">{{ __('Refunded') }}</span>
                                    @endif
                                </span>
                                @if ($group['due'])
                                    <span class="t-num block text-sm text-ink-muted">{{ __('due :date', ['date' => $group['due']->format('d M Y')]) }}</span>
                                @endif
                            </div>
                        </div>
                    </td>
                    <td data-label="{{ __('Fee') }}" class="t-num px-3 py-3 text-right text-ink">{{ $rupees(max(0.0, $group['paid'] - $group['fine'])) }}</td>
                    <td data-label="{{ __('Late fee') }}" class="t-num px-3 py-3 text-right {{ $group['fine'] > 0 ? 'text-error' : 'text-ink-muted' }}">{{ $group['fine'] > 0 ? $rupees($group['fine']) : '—' }}</td>
                    <td data-label="{{ __('Paid in all') }}" class="t-num px-3 py-3 text-right font-medium text-ink">{{ $rupees($group['paid']) }}</td>
                    <td data-cell="actions" class="px-3 py-3 text-right whitespace-nowrap">
                        {{-- The instalment with every payment on it, on one page. --}}
                        @if ($group['demand_id'])
                            <x-button href="{{ route('fees.instalment.print', $group['demand_id']) }}" target="_blank" variant="secondary" size="sm" dusk="print-instalment-{{ $group['demand_id'] }}">{{ __('Print') }}</x-button>
                        @endif
                    </td>
                </tr>
                {{-- Its receipts, one per payment. --}}
                @foreach ($group['rows'] as $row)
                    @php $receipt = $row['receipt']; @endphp
                    <tr @class(['border-b border-line-soft', 'opacity-60' => $receipt->isCancelled()]) wire:key="rcpt-{{ $g }}-{{ $receipt->id }}" dusk="receipt-{{ $receipt->id }}">
                        <td data-label="{{ __('Receipt') }}" class="t-num px-3 py-3 pl-6 text-ink">
                            ↳ {{ $receipt->receipt_no }}
                            @if ($receipt->isCancelled())
                                <span class="t-overline ml-2 text-error">{{ __('Cancelled') }}</span>
                                @if ($cancelling && $receipt->cancel_reason)
                                    <span class="block text-sm text-ink-muted">{{ $receipt->cancel_reason }}</span>
                                @endif
                            @endif
                        </td>
                        <td data-label="{{ __('Date') }}" class="t-num px-3 py-3 text-ink-soft">{{ $receipt->receipt_date->format('d M Y') }}</td>
                        <td data-label="{{ __('Mode') }}" class="px-3 py-3 text-ink-soft">{{ $receipt->mode?->name }}</td>
                        <td data-label="{{ __('Fee') }}" class="t-num px-3 py-3 text-right text-ink-soft">{{ $rupees($row['amount']) }}</td>
                        <td data-label="{{ __('Late fee') }}" class="t-num px-3 py-3 text-right {{ $row['fine'] > 0 ? 'text-error' : 'text-ink-muted' }}">{{ $row['fine'] > 0 ? $rupees($row['fine']) : '—' }}</td>
                        <td data-label="{{ __('Amount') }}" class="t-num px-3 py-3 text-right text-ink">{{ $rupees($row['amount'] + $row['fine']) }}</td>
                        <td data-cell="actions" class="px-3 py-3 text-right whitespace-nowrap">
                            <x-button href="{{ route('fees.receipt', $receipt) }}" target="_blank" variant="ghost" size="sm">{{ __('Print') }}</x-button>
                            @if ($cancelling)
                                @can('fees.receipt.cancel')
                                    @unless ($receipt->isCancelled())
                                        <x-button wire:click="start('cancel', {{ $receipt->id }})" variant="ghost" size="sm">{{ __('Cancel') }}</x-button>
                                    @endunless
                                @endcan
                                @can('fees.entry.delete')
                                    <x-delete-icon wire:click="startDelete({{ $receipt->id }}, {{ $row['line_id'] ?? 'null' }})" dusk="delete-receipt-{{ $receipt->id }}" :label="__('Delete receipt :no', ['no' => $receipt->receipt_no])" />
                                @endcan
                            @endif
                        </td>
                    </tr>
                @endforeach
                {{-- Its refunds: what went back, and what the school kept. --}}
                @foreach ($group['demand_id'] ? ($refunds[$group['demand_id']] ?? []) : [] as $r)
                    @php $refund = $r['refund']; $rline = $r['line']; @endphp
                    <tr @class(['border-b border-line-soft', 'opacity-60' => $refund->isCancelled()]) wire:key="refund-{{ $g }}-{{ $rline->id }}" dusk="refund-row-{{ $refund->id }}">
                        <td data-label="{{ __('Refund') }}" class="t-num px-3 py-3 pl-6 text-ink">
                            ↩ {{ $refund->refund_no }}
                            <span class="t-overline ml-2 {{ $refund->isCancelled() ? 'text-ink-muted' : 'text-error' }}">{{ $refund->isCancelled() ? __('Refund cancelled') : __('Refund') }}</span>
                            <span class="block text-sm text-ink-muted">{{ $refund->isCancelled() ? $refund->cancel_reason : $refund->reason }}</span>
                        </td>
                        <td data-label="{{ __('Date') }}" class="t-num px-3 py-3 text-ink-soft">{{ $refund->refunded_on->format('d M Y') }}</td>
                        <td data-label="{{ __('Mode') }}" class="px-3 py-3 text-ink-soft">
                            {{ $refund->depositAccount?->name ?? $refund->mode_code }}
                        </td>
                        <td data-label="{{ __('Fee') }}" class="t-num px-3 py-3 text-right text-ink-soft">−{{ $rupees($rline->gross_amount) }}</td>
                        <td data-label="{{ __('Late fee') }}" class="t-num px-3 py-3 text-right text-ink-muted">—</td>
                        <td data-label="{{ __('Amount') }}" class="t-num px-3 py-3 text-right text-ink">
                            −{{ $rupees($rline->net_amount) }}
                            @if ((float) $rline->deduction_amount > 0)
                                <span class="block text-sm text-ink-muted">{{ __('kept :amount', ['amount' => $rupees($rline->deduction_amount)]) }}</span>
                            @endif
                        </td>
                        <td data-cell="actions" class="px-3 py-3 text-right whitespace-nowrap">
                            @if ($canRefund && ! $refund->isCancelled())
                                <x-button wire:click="start('cancel-refund', {{ $refund->id }})" variant="ghost" size="sm" dusk="cancel-refund-{{ $refund->id }}">{{ __('Cancel refund') }}</x-button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>
</div>
