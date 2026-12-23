{{--
 | "Still out" (Wapas lena baaki): every open loan, overdue first. Filters,
 | then the list; a row's Take back opens that holder's loans in a drawer,
 | Mark lost closes one that will never come back. Expects $loans (paginator),
 | $stores, $staffHolders, $departmentHolders, $trim.
--}}
@php
    $filtered = $store !== null || $staff !== null || $department !== '' || $overdue || trim($q) !== '';
    $today = \Illuminate\Support\Carbon::today();
@endphp

<x-card :lift="false" tone="raised" accent="copper">
    <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 xl:grid-cols-4">
        <x-form.field name="q" type="search" :label="__('Search')" :helper="__('Item name or code')" wire:model.live.debounce.400ms="q" autocomplete="off" />
        @if (count($stores) > 1)
            <x-form.select name="store" :label="__('Store')" wire:model.live="store" :options="$stores" :keyed="true" :placeholder="__('Every store')" />
        @endif
        <x-form.select name="staff" :label="__('Member of staff')" wire:model.live="staff" :options="$staffHolders" :keyed="true" :placeholder="__('Every member of staff')" />
        <x-form.select name="department" :label="__('Department')" wire:model.live="department" :options="$departmentHolders" :keyed="true" :placeholder="__('Every department')" />
    </div>

    <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-line-soft pt-4">
        <x-form.checkbox name="overdue" :label="__('Only what is late')" wire:model.live="overdue" />
        <div class="flex flex-wrap gap-3">
            @if ($filtered)
                <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
            @endif
            <x-button size="sm" wire:click="startTakeBack" wire:loading.attr="disabled" wire:target="startTakeBack" dusk="returns-take-back">{{ __('Take something back') }}</x-button>
        </div>
    </div>
</x-card>

<x-card :title="__('Still out')" :lift="false" tone="raised" accent="copper" class="min-w-0">
    <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
        <p class="text-lead text-ink">{{ trans_choice('{0}Nothing out|{1}1 thing out|[2,*]:count things out', $loans->total(), ['count' => number_format($loans->total())]) }}</p>
        <div class="w-32"><x-rows-per-page /></div>
    </div>

    <div wire:loading.delay wire:target="q,store,staff,department,overdue,perPage,clearFilters,gotoPage,nextPage,previousPage" class="t-overline pb-3 text-ink-muted">{{ __('Loading…') }}</div>

    @if ($loans->isEmpty())
        <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
            <p class="t-overline text-ink-muted">{{ $filtered ? __('Nothing matches') : __('Nothing is out') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">
                {{ $filtered
                    ? __('Nothing still out matches these filters. Clear them to see everything.')
                    : __('Things that come back - lab or sports items - show here when they are given out on Stock out, until they are returned.') }}
            </p>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
            <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1" dusk="returns-still-out">
                <thead>
                    <tr class="border-b border-line bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Who has it') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Item') }}</th>
                        <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Out') }}</th>
                        <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Back') }}</th>
                        <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Still out') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Due back') }}</th>
                        <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($loans as $loan)
                        @php
                            $holderKey = $loan->staff_id !== null
                                ? 'staff:'.$loan->staff_id
                                : 'department:'.app(\App\Support\Lookups\LookupCatalogue::class)->code($loan->department_id);
                            $late = $loan->isOverdue($today);
                        @endphp
                        <tr wire:key="loan-{{ $loan->id }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-3 align-top" data-cell="identity">
                                <span class="block font-medium text-ink">{{ $loan->staff?->fullName() ?? $loan->department?->name ?? '—' }}</span>
                                <span class="t-overline block text-ink-muted">{{ $loan->staff_id !== null ? __('Staff') : __('Department') }}</span>
                            </td>
                            <td class="px-4 py-3 align-top" data-label="{{ __('Item') }}">
                                <span class="block text-ink">{{ $loan->variant->label() }}</span>
                                <span class="t-num block text-sm text-ink-muted">
                                    {{ $loan->entry?->number }} · {{ $loan->issued_on->format('d/m/Y') }}@if (count($stores) > 1) · {{ $loan->store?->name }}@endif
                                </span>
                            </td>
                            <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Out') }}">{{ $trim($loan->qty_out) }} {{ $loan->variant->item->unit->code }}</td>
                            <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Back') }}">{{ $trim($loan->qty_returned) }}</td>
                            <td class="t-num px-4 py-3 text-right align-top font-medium text-ink" data-label="{{ __('Still out') }}">{{ $trim($loan->outstanding()) }}</td>
                            <td class="px-4 py-3 align-top" data-label="{{ __('Due back') }}">
                                @if ($loan->due_back_date)
                                    <span @class(['t-num block', 'font-medium text-error' => $late, 'text-ink-soft' => ! $late])>{{ $loan->due_back_date->format('d/m/Y') }}</span>
                                    @if ($late)
                                        <span class="t-overline mt-1 inline-block bg-error-fill px-2 py-0.5 text-error">{{ __('Late') }}</span>
                                    @endif
                                @else
                                    <span class="text-ink-muted">{{ __('No date') }}</span>
                                @endif
                            </td>
                            <td class="px-6 py-3 text-right align-top whitespace-nowrap" data-cell="actions">
                                <div class="flex flex-wrap justify-end gap-2">
                                    <x-button size="sm" variant="ghost" wire:click="startTakeBack('{{ $holderKey }}')" wire:loading.attr="disabled" wire:target="startTakeBack" dusk="loan-take-back-{{ $loan->id }}">{{ __('Take back') }}</x-button>
                                    <x-button size="sm" variant="ghost-danger" wire:click="askLost({{ $loan->id }})" wire:loading.attr="disabled" wire:target="askLost({{ $loan->id }})" dusk="loan-lost-{{ $loan->id }}">{{ __('Mark lost') }}</x-button>
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($loans->hasPages())
            <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $loans->onEachSide(0)->links() }}</div>
        @endif
    @endif
</x-card>
