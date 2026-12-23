{{--
 | Receipt mode changes (owner, 2026-11-20): every "Change mode" made on a
 | receipt in Collect fees - was, became, why, who, when. Read-only.
--}}
@php use App\Support\Fees\Money; @endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('Receipt mode changes')"
        :subtitle="__('Every receipt whose payment mode or bank account was changed after it was issued. Accounts moved the money with it.')"
    >
        @if ($changes->total() > 0)
            <x-slot:actions>
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export" dusk="mode-changes-export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    {{-- ----------------------------------------------------------- filters --}}
    <x-filter-card>
        <x-filter-card.field date>
            <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
        </x-filter-card.field>
        <x-filter-card.field date>
            <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
        </x-filter-card.field>
        <x-filter-card.field wide>
            <x-form.field
                name="search" :label="__('Search')" wire:model.live.debounce.400ms="search"
                placeholder="{{ __('Receipt no., name or admission no.') }}"
            />
        </x-filter-card.field>
    </x-filter-card>

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        @if ($changes->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ __('No mode changes in this range') }}</p>
                <p class="mt-1 text-body text-ink-muted">{{ __('They appear here when "Change mode" is used on a receipt in Collect fees.') }}</p>
            </div>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[64rem] border-collapse text-body" data-stack data-pin="1">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Receipt') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Was') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Became') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Reason') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Changed by') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($changes as $change)
                            @php $receipt = $change->receipt; $student = $receipt?->student; @endphp
                            <tr class="u-row border-b border-line-soft last:border-0" wire:key="mode-change-{{ $change->id }}">
                                <td class="px-4 py-3 whitespace-nowrap" data-cell="identity">
                                    @if ($receipt)
                                        <a href="{{ route('fees.receipt', $receipt) }}" target="_blank" class="t-num font-medium text-ink underline-offset-4 hover:underline">{{ $receipt->receipt_no }}</a>
                                        <span class="t-num block text-sm text-ink-muted">{{ $receipt->receipt_date->format('d M Y') }}</span>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-2.5 py-3" data-label="{{ __('Student') }}">
                                    @if ($student)
                                        <a href="{{ route('fees.student', $student) }}" wire:navigate class="whitespace-nowrap text-ink underline-offset-4 hover:underline">{{ $student->fullName() }}</a>
                                        <x-rte-badge :rte="$student->is_rte" class="ml-1" />
                                        <span class="t-num block text-sm text-ink-muted">{{ $student->admission_no }}</span>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Amount') }}">{{ $receipt ? Money::group((float) $receipt->total_amount) : '—' }}</td>
                                <td class="px-2.5 py-3" data-label="{{ __('Was') }}">
                                    <span class="text-ink-soft">{{ $change->fromMode?->name ?? '—' }}</span>
                                    @if ($change->fromAccount)
                                        <span class="block text-sm text-ink-muted">{{ $change->fromAccount->name }}</span>
                                    @endif
                                    @if ($change->from_instrument_no)
                                        <span class="t-num block text-sm text-ink-muted">{{ __('Ref. :no', ['no' => $change->from_instrument_no]) }}</span>
                                    @endif
                                </td>
                                <td class="px-2.5 py-3" data-label="{{ __('Became') }}">
                                    <span class="font-medium text-ink">{{ $change->toMode?->name ?? '—' }}</span>
                                    @if ($change->toAccount)
                                        <span class="block text-sm text-ink-muted">{{ $change->toAccount->name }}</span>
                                    @endif
                                    @if ($change->to_instrument_no)
                                        <span class="t-num block text-sm text-ink-muted">{{ __('Ref. :no', ['no' => $change->to_instrument_no]) }}</span>
                                    @endif
                                </td>
                                <td class="px-2.5 py-3" data-label="{{ __('Reason') }}">
                                    <span class="block max-w-[16rem]">{{ $change->reason }}</span>
                                </td>
                                <td class="px-4 py-3" data-label="{{ __('Changed by') }}">
                                    <span class="block whitespace-nowrap text-ink">{{ $change->changedBy?->name ?? '—' }}</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $change->created_at->format('d M Y, h:i A') }}</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($changes->hasPages())
            <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">
                {{ $changes->onEachSide(0)->links() }}
            </div>
        @endif
    </x-card>
</div>
