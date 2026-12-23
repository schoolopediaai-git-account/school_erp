{{--
 | The orders, newest first: number, date, shop, store, items, total,
 | "send by" and the state in words. A row opens the order.
 | Expects $rows (paginator), $statuses, $vendors, $stores, $hasFilters.
--}}
@php
    use App\Support\Fees\Money;

    $multiStore = count($stores) > 1;
@endphp

<x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
    <div class="mb-6 flex flex-col gap-6 border-b border-line-soft pb-6">
        <div class="grid grid-cols-1 gap-6 sm:grid-cols-2 lg:grid-cols-3">
            <x-form.select name="status" :label="__('Status')" :options="$statuses" :keyed="true" :placeholder="__('Every status')" wire:model.live="status" />
            <x-form.select name="shop" :label="__('Shop')" :options="$vendors" :keyed="true" :placeholder="__('Every shop')" wire:model.live="shop" />
            <x-form.field name="search" type="search" :label="__('Order number')" :placeholder="__('Like ORD/2026-27/0003')" wire:model.live.debounce.400ms="search" autocomplete="off" />
        </div>
        <div class="flex flex-wrap items-center justify-between gap-4">
            <p class="t-overline text-ink-muted" wire:loading.class="opacity-50" wire:target="status,shop,search">
                {{ trans_choice('{0}No orders|{1}1 order|[2,*]:count orders', $rows->total(), ['count' => number_format($rows->total())]) }}
            </p>
            <div class="flex flex-wrap items-end gap-3">
                @if ($hasFilters)
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                @endif
                <div class="w-32"><x-rows-per-page /></div>
            </div>
        </div>
    </div>

    <div wire:loading.class="opacity-60" wire:target="status,shop,search,perPage,gotoPage,nextPage,previousPage">
        @if ($rows->isEmpty())
            <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-10" data-state="no-orders">
                <p class="t-overline text-ink-muted">{{ $hasFilters ? __('Nothing matches') : __('No orders yet') }}</p>
                <p class="max-w-xl text-lead leading-7 text-ink-soft">
                    {{ $hasFilters
                        ? __('No order matches these filters. Try another status or shop, or clear the filters.')
                        : __('Press “New order”, choose the shop and add what you want. You can also start one from “Running low” on the Stock page, or from What to order.') }}
                </p>
            </div>
        @else
            <div @class(['overflow-x-auto md:-mx-6', 'md:-mb-6' => ! $rows->hasPages()])>
                <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1" dusk="orders-table">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Order') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Date') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Shop') }}</th>
                            @if ($multiStore)
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Store') }}</th>
                            @endif
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Items') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Total') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Send by') }}</th>
                            <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr wire:key="order-{{ $row->id }}" @class(['u-row border-b border-line-soft last:border-0', 'bg-surface-tint' => $openId === $row->id])>
                                <td class="t-num px-6 py-3 align-top whitespace-nowrap" data-cell="identity">
                                    <button type="button" wire:click="show({{ $row->id }})" class="text-left font-medium text-ink underline-offset-4 hover:text-copper-text hover:underline" dusk="order-open-{{ $row->id }}">{{ $row->number }}</button>
                                </td>
                                <td class="t-num px-4 py-3 align-top whitespace-nowrap text-ink-soft" data-label="{{ __('Date') }}">{{ $row->order_date->format('d/m/Y') }}</td>
                                <td class="px-4 py-3 align-top text-ink" data-label="{{ __('Shop') }}">{{ $row->vendor?->name ?? '—' }}</td>
                                @if ($multiStore)
                                    <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Store') }}">{{ $row->store?->name }}</td>
                                @endif
                                <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Items') }}">{{ $row->lines_count }}</td>
                                <td class="t-num px-4 py-3 text-right align-top font-medium text-ink" data-label="{{ __('Total') }}">{{ Money::rupees((float) $row->total_amount) }}</td>
                                <td class="t-num px-4 py-3 align-top whitespace-nowrap text-ink-soft" data-label="{{ __('Send by') }}">{{ $row->expected_on?->format('d/m/Y') ?? '—' }}</td>
                                <td class="px-6 py-3 align-top" data-label="{{ __('Status') }}">
                                    @include('livewire.inventory.purchase-orders.status', ['order' => $row])
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @if ($rows->hasPages())
        <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $rows->onEachSide(0)->links() }}</div>
    @endif
</x-card>
