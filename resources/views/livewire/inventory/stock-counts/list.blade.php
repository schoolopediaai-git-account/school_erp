{{-- The counts, newest first, with their state in words. Expects $rows (paginator), $stores. --}}
@php
    $statuses = [
        'draft' => __('Counting'),
        'submitted' => __('Waiting to be passed'),
        'approved' => __('Passed'),
        'rejected' => __('Refused'),
    ];
    $filtered = $store !== null || $status !== '';
@endphp

<x-card :title="__('Counts')" :lift="false" tone="raised" accent="copper" class="min-w-0">
    <div class="mb-5 grid grid-cols-1 gap-5 border-b border-line-soft pb-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="w-32 sm:col-start-2 sm:justify-self-end xl:col-start-4"><x-rows-per-page /></div>
        @if (count($stores) > 1)
            <x-form.select name="store" :label="__('Store')" wire:model.live="store" :options="$stores" :keyed="true" :placeholder="__('Every store')" />
        @endif
        <x-form.select name="status" :label="__('Status')" wire:model.live="status" :options="$statuses" :keyed="true" :placeholder="__('Every status')" />
    </div>

    <div wire:loading.delay wire:target="store,status,perPage,gotoPage,nextPage,previousPage" class="t-overline pb-3 text-ink-muted">{{ __('Loading…') }}</div>

    @if ($rows->isEmpty())
        <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
            <p class="t-overline text-ink-muted">{{ $filtered ? __('Nothing matches') : __('No counts yet') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ $filtered ? __('No counts match these filters.') : __('Count each store at least once a year - in March, before the year closes. “Start a count” lists everything the store should have.') }}</p>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
            <table class="w-full min-w-[44rem] border-collapse text-body" data-stack data-pin="1" dusk="counts-table">
                <thead>
                    <tr class="border-b border-line bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Store') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Date') }}</th>
                        <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Counted') }}</th>
                        <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Differences') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('By') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Status') }}</th>
                        <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="count-{{ $row->id }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="px-6 py-3 align-top font-medium text-ink" data-cell="identity">{{ $row->store?->name }}</td>
                            <td class="t-num px-4 py-3 align-top whitespace-nowrap text-ink-soft" data-label="{{ __('Date') }}">{{ $row->counted_on->format('d/m/Y') }}</td>
                            <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Counted') }}">{{ $row->counted_count }}</td>
                            <td class="t-num px-4 py-3 text-right align-top text-ink-soft" data-label="{{ __('Differences') }}">{{ $row->differences_count }}</td>
                            <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('By') }}">{{ $row->counter?->name ?? '—' }}</td>
                            <td class="px-4 py-3 align-top" data-label="{{ __('Status') }}">@include('livewire.inventory.stock-counts.status', ['row' => $row])</td>
                            <td class="px-6 py-3 text-right align-top whitespace-nowrap" data-cell="actions">
                                <x-button size="sm" :variant="$row->status === 'draft' ? 'primary' : 'ghost'" wire:click="openCount({{ $row->id }})" wire:loading.attr="disabled" wire:target="openCount({{ $row->id }})" dusk="count-open-{{ $row->id }}">
                                    {{ match ($row->status) { 'draft' => __('Carry on counting'), 'submitted' => __('Review'), default => __('Open') } }}
                                </x-button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($rows->hasPages())
            <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $rows->onEachSide(0)->links() }}</div>
        @endif
    @endif
</x-card>
