{{-- Fee transactions: one row a payment, with its transaction number, bank and account. --}}
@php use App\Support\Fees\Money; @endphp

<div class="flex flex-col gap-8">
    <x-page-header :title="__('Fee transactions')" :subtitle="__('Every payment on its own row, with its transaction number, bank and account.')">
        @if ($lines->total() > 0)
            <x-slot:actions>
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    @include('livewire.reports.partials.fee-collection-filters')

    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                {{ trans_choice('{0}No transactions|{1}1 transaction|[2,*]:count transactions', $lines->total(), ['count' => number_format($lines->total())]) }}
            </p>
            <div class="w-32">
                <x-rows-per-page :options="$pageSizes" />
            </div>
        </div>

        @if ($lines->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('No transactions in this range') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('Try a wider date range, or clear the filters.') }}</p>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[70rem] border-collapse text-body" data-stack>
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Date') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Receipt no') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Board') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Mode') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Transaction no') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Bank / account') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Fees') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Late fee') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                            @if ($relief !== null)
                                <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Relief') }}</th>
                            @endif
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Collected by') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $isRelief = $row['relief'];
                                $void = $row['status'] === 'CANCELLED';
                            @endphp
                            <tr @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-alt' => $isRelief, 'text-ink-muted' => $void]) wire:key="txn-{{ $row['key'] }}">
                                <td class="t-num px-4 py-3 whitespace-nowrap" data-label="{{ __('Date') }}">
                                    <span class="inline-flex items-center gap-2">
                                        {{ $row['date']->format('d M Y') }}
                                        @if ($canDelete && (! $isRelief || in_array($row['type'], \App\Services\FeeEntryRemovalService::RELIEF, true)))
                                            <x-delete-icon wire:click="askRemove('{{ $row['key'] }}')" dusk="delete-{{ $row['key'] }}" :label="__('Delete this entry of :name', ['name' => $row['student']])" />
                                        @endif
                                    </span>
                                </td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Receipt no') }}">
                                    @if ($isRelief)
                                        <span class="t-overline border border-line-strong px-2 py-0.5 text-ink-muted">{{ $row['type_label'] }}</span>
                                    @else
                                        @can('fees.collect')
                                            <a href="{{ route('fees.receipt', $row['id']) }}" target="_blank" rel="noopener" @class(['t-num underline-offset-4 hover:underline', 'text-ink' => ! $void, 'line-through' => $void])>{{ $row['receipt_no'] }}</a>
                                        @else
                                            <span @class(['t-num', 'line-through' => $void])>{{ $row['receipt_no'] }}</span>
                                        @endcan
                                        @if ($void)
                                            <span class="t-overline ml-2 bg-error-fill px-2 py-0.5 text-error">{{ __('Cancelled') }}</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="px-2.5 py-3" data-cell="identity">
                                    @can('fees.dues')
                                        <a href="{{ route('fees.student', $row['student_id']) }}" wire:navigate @class(['block font-medium whitespace-nowrap underline-offset-4 hover:underline', 'text-ink' => ! $void])>{{ $row['student'] }}</a>
                                    @else
                                        <span class="block font-medium whitespace-nowrap">{{ $row['student'] }}</span>
                                    @endcan
                                    <span class="t-num block text-sm whitespace-nowrap text-ink-muted">{{ $row['admission_no'] }}</span>
                                </td>
                                {{-- Shown on this report (owner, 2026-12-06), unlike the ERP's other lists. --}}
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Board') }}">{{ $row['board'] }}</td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row['class'] }}</td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Mode') }}">{{ $row['mode'] }}</td>
                                <td class="t-num px-2.5 py-3" data-label="{{ __('Transaction no') }}">{{ $row['txn_no'] !== '' ? $row['txn_no'] : '—' }}</td>
                                <td class="px-2.5 py-3" data-label="{{ __('Bank / account') }}">{{ collect([$row['bank'], $row['account']])->filter()->implode(' → ') ?: '—' }}</td>
                                @foreach (['fees' => __('Fees'), 'fine' => __('Late fee'), 'total' => __('Amount')] as $key => $label)
                                    <td @class(['t-num px-2.5 py-3 text-right whitespace-nowrap', 'font-medium' => $key === 'total', 'line-through' => $void && $key === 'total']) data-label="{{ $label }}">{{ $isRelief ? '—' : Money::group((float) $row[$key]) }}</td>
                                @endforeach
                                @if ($relief !== null)
                                    <td class="t-num px-2.5 py-3 text-right whitespace-nowrap italic" data-label="{{ __('Relief') }}">{{ $isRelief ? Money::group((float) $row['relief_amount']) : '—' }}</td>
                                @endif
                                <td class="px-4 py-3" data-label="{{ __('Collected by') }}"><x-by-at :name="$row['by']" :at="$row['at']" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-line bg-surface-sunk">
                            <td colspan="8" class="t-overline px-4 py-3 text-ink-muted" data-cell="identity">{{ __('Total (all pages)') }}</td>
                            @foreach (['fees' => __('Fees'), 'fine' => __('Late fee'), 'total' => __('Amount')] as $key => $label)
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink" data-label="{{ $label }}">{{ $totals['receipts'] ? Money::group($totals[$key]) : '—' }}</td>
                            @endforeach
                            @if ($relief !== null)
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap italic" data-label="{{ __('Relief') }}">{{ Money::group($relief['total']) }}</td>
                            @endif
                            <td class="px-4 py-3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            @if ($lines->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $lines->onEachSide(0)->links() }}</div>
            @endif
        @endif
    </x-card>

    @include('livewire.reports.partials.fee-entry-delete')
</div>
