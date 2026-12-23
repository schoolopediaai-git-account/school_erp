{{--
 | What to order (Kitna mangwana hai, §5.9) - M19-36.
 |
 | One plain line on top ("120 students are waiting for their kit; to give
 | everyone, order 45 pcs more across 6 sizes"), the store filter and a
 | toggle for every size, then item, size, still to give, in stock and - in
 | bold - to order. Pieces only, no money. Figures are duesShortfall()'s.
--}}
@php
    use App\Services\Inventory\StockListService;

    $qty = fn ($v) => StockListService::qty($v);
    $multiStore = count($stores) > 1;
    $storeName = $store !== '' ? ($stores[(int) $store] ?? '') : null;
    $oneUnit = count($summary['units']) === 1 ? $summary['units'][0] : null;
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('What to order')"
        :subtitle="__('Sets paid for and still to give, size by size, against what is in stock.')"
    >
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-3 sm:justify-end">
                @can('inventory.entry')
                    <x-button variant="ghost" :href="route('inventory.handover')" wire:navigate dusk="go-handover">{{ __('Still to give') }}</x-button>
                    {{-- M19-09: a new order to a shop, filled with what to order. --}}
                    @if ($counts['short'] > 0)
                        <x-button :href="route('inventory.orders', array_filter(['from' => 'shortfall', 'store' => $store]))" wire:navigate dusk="order-these">{{ __('Order these') }}</x-button>
                    @endif
                @endcan
                @if ($counts['all'] > 0)
                    <x-button variant="ghost" wire:click="export" wire:loading.attr="disabled" wire:target="export" dusk="export-shortfall">
                        <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="h-3.5 w-3.5" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 13.5h11"/></svg>
                        <span wire:loading.remove wire:target="export">{{ __('Export to Excel') }}</span>
                        <span wire:loading wire:target="export">{{ __('Preparing…') }}</span>
                    </x-button>
                @endif
            </div>
        </x-slot:actions>
    </x-page-header>

    {{-- ================================================ in plain words --}}
    <p @class([
        'border-l-[3px] px-5 py-4 text-lead leading-7 text-ink',
        'border-l-copper bg-surface-tint' => bccomp($summary['to_order'], '0', 3) > 0,
        'border-l-success bg-success-fill' => bccomp($summary['to_order'], '0', 3) === 0,
    ]) data-summary>
        @if ($summary['students'] === 0)
            {{ __('Nobody is waiting for a set. Nothing needs ordering for it.') }}
        @elseif (bccomp($summary['to_order'], '0', 3) === 0)
            {{ trans_choice('{1}1 student is waiting for a set, and :store has enough to give it now.|[2,*]:count students are waiting for their set, and :store has enough to give everyone now.', $summary['students'], ['count' => number_format($summary['students']), 'store' => $storeName ?? __('the stock')]) }}
        @else
            {{ trans_choice('{1}1 student is waiting for a set.|[2,*]:count students are waiting for their set.', $summary['students'], ['count' => number_format($summary['students'])]) }}
            {{ $oneUnit !== null
                ? trans_choice('{1}To give everyone, order :qty :unit more, of 1 size.|[2,*]To give everyone, order :qty :unit more, across :count sizes.', $summary['sizes'], ['qty' => $qty($summary['to_order']), 'unit' => $oneUnit, 'count' => $summary['sizes']])
                : trans_choice('{1}To give everyone, order more of 1 size, below.|[2,*]To give everyone, order more of :count sizes, below.', $summary['sizes'], ['count' => $summary['sizes']]) }}
        @endif
    </p>

    <x-card tone="raised" accent="copper" :lift="false">
        <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6">
            <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3 sm:items-end">
                @if ($multiStore)
                    <x-form.select name="store" :label="__('Store')" :options="$stores" keyed :placeholder="__('All stores')" wire:model.live="store" />
                @endif
                <div class="flex items-end pb-2">
                    <x-form.checkbox name="all" :label="__('Show every size, also those in stock')" wire:model.live="all" />
                </div>
            </div>
            <p class="t-overline text-ink-muted" wire:loading.class="opacity-50" wire:target="store,all">
                {{ $all
                    ? trans_choice('{0}No sizes|{1}1 size|[2,*]:count sizes', $counts['all'], ['count' => $counts['all']])
                    : trans_choice('{0}Nothing to order|{1}1 size to order|[2,*]:count sizes to order', $counts['short'], ['count' => $counts['short']]) }}
            </p>
        </div>

        <div wire:loading.class="opacity-60" wire:target="store,all">
            @if ($rows === [])
                <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10" data-state="no-rows">
                    <p class="t-overline text-ink-muted">{{ __('Nothing to order') }}</p>
                    <p class="max-w-xl text-lead leading-7 text-ink-soft">
                        {{ $counts['all'] === 0 ? __('No set is waiting to be given.') : __('There is enough in stock for every set still to give.') }}
                    </p>
                    @if ($counts['all'] > 0 && ! $all)
                        <x-button variant="ghost" size="sm" wire:click="$set('all', true)">{{ __('Show every size') }}</x-button>
                    @endif
                </div>
            @else
                <div class="overflow-x-auto md:-mx-6 md:-mb-6">
                    <table class="w-full border-collapse text-body" data-stack data-pin>
                        <thead>
                            <tr class="bg-surface-sunk text-left">
                                <th class="t-overline px-6 py-3 font-medium text-ink-muted">{{ __('Item') }}</th>
                                <th class="t-overline px-4 py-3 font-medium text-ink-muted">{{ __('Size') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('Still to give') }}</th>
                                <th class="t-overline px-4 py-3 text-right font-medium text-ink-muted">{{ __('In stock') }}</th>
                                <th class="t-overline px-6 py-3 text-right font-medium text-ink-muted">{{ __('To order') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rows as $r)
                                @php $needs = bccomp($r['to_order'], '0', 3) > 0; @endphp
                                <tr wire:key="short-{{ $r['item_id'] }}-{{ $r['item_variant_id'] ?? 'none' }}" class="border-b border-line-soft last:border-0"
                                    data-row="{{ $r['item'] }} · {{ $r['item_variant_id'] === null ? 'none' : $r['size'] }}">
                                    <td class="px-6 py-3 align-top font-medium text-ink" data-cell="identity">{{ $r['item'] }}</td>
                                    <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Size') }}">
                                        @if ($r['item_variant_id'] === null)
                                            <span class="text-ink-muted">{{ __('Size not noted') }}</span>
                                        @else
                                            {{ $r['size'] !== '' && $r['size'] !== null ? $r['size'] : '—' }}
                                        @endif
                                    </td>
                                    <td class="t-num px-4 py-3 text-right align-top text-ink" data-label="{{ __('Still to give') }}">{{ $qty($r['pending']) }} <span class="text-sm text-ink-muted">{{ $r['unit'] }}</span></td>
                                    <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('In stock') }}">{{ $qty($r['in_stock']) }}</td>
                                    <td @class(['t-num px-6 py-3 text-right align-top', 'font-semibold text-ink' => $needs, 'text-ink-muted' => ! $needs]) data-label="{{ __('To order') }}" data-to-order>
                                        {{ $needs ? $qty($r['to_order']) : __('None') }}@if ($needs) <span class="text-sm font-normal text-ink-muted">{{ $r['unit'] }}</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </x-card>

    <p class="text-sm leading-6 text-ink-muted">{{ __('“Size not noted” counts the children whose size is not known yet, against the stock left once the noted sizes are covered. Note a size on Still to give and it moves to that size.') }}</p>
</div>
