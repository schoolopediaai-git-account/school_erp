{{-- Deleted fees: what was deleted, who deleted it, when and why. Read-only. --}}
@php use App\Support\Fees\Money; @endphp

<div class="flex flex-col gap-8">
    <x-page-header :title="__('Deleted fees')" :subtitle="__('Every fee entry that was deleted: what it was, who deleted it, when and why.')">
        @if ($deletions->total() > 0)
            <x-slot:actions>
                <x-button wire:click="export" variant="ghost" wire:loading.attr="disabled" wire:target="export">
                    <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                    <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                </x-button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-filter-card>
        <x-filter-card.field date><x-form.date name="from" :label="__('Deleted from')" :value="$from" range="any" required wire:model.live="from" /></x-filter-card.field>
        <x-filter-card.field date><x-form.date name="to" :label="__('Deleted to')" :value="$to" range="any" required wire:model.live="to" /></x-filter-card.field>
        <x-filter-card.field wide><x-form.field name="search" :label="__('Search')" wire:model.live.debounce.400ms="search" placeholder="{{ __('Name, admission or receipt no.') }}" /></x-filter-card.field>
        <x-filter-card.field><x-form.select name="class" :label="__('Class')" wire:model.live="class" :options="$classes" :placeholder="__('All classes')" /></x-filter-card.field>
        <x-filter-card.field>
            <x-form.select name="section" :label="__('Section')" wire:model.live="section" :options="$sections" :placeholder="$class ? __('All sections') : __('Pick a class first')" :disabled="! $class" />
        </x-filter-card.field>
        <x-filter-card.field><x-form.select name="mode" :label="__('Payment mode')" wire:model.live="mode" :options="$modes" :keyed="true" :placeholder="__('Every mode')" /></x-filter-card.field>
        @if ($companies !== [])
            <x-filter-card.field><x-form.select name="company" :label="__('School')" wire:model.live="company" :options="$companies" :keyed="true" :placeholder="__('All schools')" /></x-filter-card.field>
        @endif
    </x-filter-card>

    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">{{ trans_choice('{0}Nothing deleted|{1}1 entry deleted|[2,*]:count entries deleted', $deletions->total(), ['count' => number_format($deletions->total())]) }}</p>
            <div class="w-32"><x-rows-per-page :options="$pageSizes" /></div>
        </div>

        @if ($deletions->isEmpty())
            <p class="px-2 py-12 text-center text-lead text-ink">{{ __('No fee entry was deleted in this range.') }}</p>
        @else
            <div class="overflow-x-auto md:-mx-6">
                <table class="w-full min-w-[64rem] border-collapse text-body" data-stack>
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Deleted on') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Receipt') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Student') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Class') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Fee') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Mode') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Late fee') }}</th>
                            <th class="t-overline px-2.5 py-3 text-right text-ink-muted">{{ __('Amount') }}</th>
                            <th class="t-overline px-2.5 py-3 text-ink-muted">{{ __('Reason') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Deleted by') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($deletions as $row)
                            <tr class="u-row border-b border-line-soft last:border-0" wire:key="deletion-{{ $row->id }}">
                                <td class="t-num px-4 py-3 whitespace-nowrap" data-label="{{ __('Deleted on') }}">{{ $row->deleted_on?->format('d M Y') }}<span class="block text-sm text-ink-muted">{{ $row->deleted_on?->format('h:i A') }}</span></td>
                                <td class="t-num px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Receipt') }}">{{ $row->receipt_no ?? '—' }}<span class="block text-sm text-ink-muted">{{ $row->entry_date->format('d M Y') }}</span></td>
                                <td class="px-2.5 py-3" data-cell="identity">
                                    <span class="flex items-center font-medium whitespace-nowrap text-ink">{{ $row->student?->fullName() ?? '—' }}@if ($row->student)<x-rte-badge :student="$row->student" class="ml-1 shrink-0" />@endif</span>
                                    <span class="t-num block text-sm text-ink-muted">{{ $row->student?->admission_no }}</span>
                                </td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Class') }}">{{ $row->student?->enrollments->first()?->classLabel() ?? '—' }}</td>
                                <td class="px-2.5 py-3" data-label="{{ __('Fee') }}">{{ $row->label }}<span class="block text-sm text-ink-muted">{{ $typeOf($row) }}</span></td>
                                <td class="px-2.5 py-3 whitespace-nowrap" data-label="{{ __('Mode') }}">{{ $row->mode?->name ?? '—' }}</td>
                                <td class="t-num px-2.5 py-3 text-right whitespace-nowrap" data-label="{{ __('Late fee') }}">{{ Money::group((float) $row->fine_amount) }}</td>
                                <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink" data-label="{{ __('Amount') }}">{{ Money::group((float) $row->amount) }}</td>
                                <td class="px-2.5 py-3" data-label="{{ __('Reason') }}"><span class="block max-w-[16rem]">{{ $row->reason }}</span></td>
                                <td class="px-4 py-3" data-label="{{ __('Deleted by') }}"><x-by-at :name="$row->deletedBy?->name" :at="$row->deleted_on" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="border-t border-line bg-surface-sunk">
                            <td colspan="7" class="t-overline px-4 py-3 text-ink-muted" data-cell="identity">{{ __('Total (all pages)') }}</td>
                            <td class="t-num px-2.5 py-3 text-right font-medium whitespace-nowrap text-ink" data-label="{{ __('Amount') }}">{{ Money::group($total) }}</td>
                            <td colspan="2" class="px-4 py-3" data-stack-hide></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            @if ($deletions->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $deletions->onEachSide(0)->links() }}</div>
            @endif
        @endif
    </x-card>
</div>
