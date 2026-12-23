{{-- Inventory setup: the Items tab (M19-19). --}}
@php
    use App\Support\Fees\Money;

    $qty = fn ($v) => $v === null ? null : rtrim(rtrim((string) $v, '0'), '.');
    $filtered = trim($search) !== '' || $categoryFilter !== '';
@endphp

@if (! $hasItems)
    {{-- First visit: the starter units, categories and Main store are made already. --}}
    <x-card :title="__('Start here: add your first item')" tone="raised" accent="copper" :lift="false">
        <div class="flex flex-col items-start gap-6">
            <ol class="flex flex-col gap-3 text-body leading-6 text-ink-soft">
                <li class="flex gap-3"><span class="t-num text-copper-text">1</span><span>{{ __('Add an item — only its name and the unit it is counted in are needed. Uniforms can have sizes, such as 26, 28, 30.') }}</span></li>
                <li class="flex gap-3"><span class="t-num text-ink-muted">2</span><span>{{ __('Bring its stock in on Stock in, or load the starting stock from Excel.') }}</span></li>
                <li class="flex gap-3"><span class="t-num text-ink-muted">3</span><span>{{ __('Give it out on Stock out. The stock goes down by itself.') }}</span></li>
            </ol>
            <p class="text-sm leading-6 text-ink-muted">{{ __('Common units (pcs, box, dozen, kg…), categories (Stationery, Uniform, Books…) and a Main store are ready. Change them on their tabs whenever you like.') }}</p>
            <x-button wire:click="addItem" wire:loading.attr="disabled" wire:target="addItem" dusk="add-first-item">{{ __('Add your first item') }}</x-button>
        </div>
    </x-card>
@else
    <x-card tone="raised" accent="copper" :lift="false">
        <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6">
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">
                <x-form.field
                    name="search"
                    type="search"
                    :label="__('Search')"
                    :placeholder="__('Name or code')"
                    wire:model.live.debounce.400ms="search"
                />
                <x-form.select name="categoryFilter" :label="__('Category')" :options="$categoryOptions" keyed :placeholder="__('All categories')" wire:model.live="categoryFilter" />
            </div>

            <div class="flex flex-wrap items-center justify-between gap-4">
                <p class="t-overline text-ink-muted" wire:loading.class="opacity-50" wire:target="search,categoryFilter">
                    {{ trans_choice('{0}No items|{1}1 item|[2,*]:count items', $items->total(), ['count' => number_format($items->total())]) }}
                </p>
                <div class="flex flex-wrap items-end gap-3">
                    @if ($filtered)
                        <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                    @endif
                    <div class="w-32"><x-rows-per-page /></div>
                </div>
            </div>
        </div>

        @if ($items->isEmpty())
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10">
                <p class="t-overline text-ink-muted">{{ __('No match') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ __('No item matches. Try fewer letters, or clear the filters.') }}</p>
                <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $items->hasPages()])>
                <table class="w-full border-collapse text-body md:min-w-[56rem]" data-stack data-pin="1">
                    <thead>
                        <tr class="bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Item') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Category') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Unit') }}</th>
                            <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Sizes') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Remind below') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Buy rate') }}</th>
                            <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Sale rate') }}</th>
                            <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $item)
                            <tr wire:key="item-{{ $item->id }}" class="u-row border-b border-line-soft last:border-0">
                                <td class="px-6 py-3 align-top" data-cell="identity">
                                    <button type="button" wire:click="editItem({{ $item->id }})" class="text-left font-medium text-ink transition-colors hover:text-copper-text">{{ $item->name }}</button>
                                    @if ($item->code || ! $item->is_active || $item->is_returnable)
                                        <span class="t-overline block text-ink-muted">
                                            {{ collect([
                                                $item->code,
                                                $item->is_returnable ? __('Comes back') : null,
                                                ! $item->is_active ? __('Not in use') : null,
                                            ])->filter()->implode(' · ') }}
                                        </span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Category') }}">{{ $item->category?->name ?? '—' }}</td>
                                <td class="t-num px-4 py-3 align-top text-ink-soft" data-label="{{ __('Unit') }}">{{ $item->unit->code }}</td>
                                <td class="px-4 py-3 align-top" data-label="{{ __('Sizes') }}">
                                    @if ($item->variants->isEmpty())
                                        <span class="text-ink-muted">—</span>
                                    @else
                                        <ul class="flex flex-wrap gap-2">
                                            @foreach ($item->variants as $variant)
                                                <li class="t-num border border-line px-2 py-0.5 text-sm text-ink">{{ $variant->size }}</li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </td>
                                <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Remind below') }}">{{ $item->reorder_level !== null ? $qty($item->reorder_level).' '.$item->unit->code : '—' }}</td>
                                <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Buy rate') }}">{{ $item->purchase_rate !== null ? Money::rupees((float) $item->purchase_rate) : '—' }}</td>
                                <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Sale rate') }}">{{ $item->sale_rate !== null ? Money::rupees((float) $item->sale_rate) : '—' }}</td>
                                <td class="px-6 py-3 align-top" data-cell="actions">
                                    <div class="flex items-center justify-end">
                                        <x-button size="sm" variant="ghost" wire:click="editItem({{ $item->id }})" wire:loading.attr="disabled" wire:target="editItem({{ $item->id }})" dusk="edit-item-{{ $item->id }}">{{ __('Edit') }}</x-button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($items->hasPages())
                <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $items->onEachSide(0)->links() }}</div>
            @endif
        @endif
    </x-card>
@endif
