{{--
 | The write-offs, newest first, with what went, why, its value and its
 | state. Expects $rows (paginator), $stores, $photoUrl, $money.
--}}
@php
    $trim = fn ($q) => str_contains((string) $q, '.') ? rtrim(rtrim((string) $q, '0'), '.') : (string) $q;
    $statuses = ['pending' => __('Waiting to be passed'), 'posted' => __('Done'), 'rejected' => __('Refused')];
@endphp

<x-card :title="__('Recent entries')" :lift="false" tone="raised" accent="copper" class="min-w-0">
    <div class="mb-5 grid grid-cols-1 gap-5 border-b border-line-soft pb-4 sm:grid-cols-2 xl:grid-cols-4">
        <div class="w-32 sm:col-start-2 sm:justify-self-end xl:col-start-4"><x-rows-per-page /></div>
        <x-form.select name="status" :label="__('Status')" wire:model.live="status" :options="$statuses" :keyed="true" :placeholder="__('Every status')" />
    </div>

    <div wire:loading.delay wire:target="status,perPage,gotoPage,nextPage,previousPage" class="t-overline pb-3 text-ink-muted">{{ __('Loading…') }}</div>

    @if ($rows->isEmpty())
        <div class="flex flex-col items-start gap-4 border border-line bg-surface-alt px-6 py-8">
            <p class="t-overline text-ink-muted">{{ $status !== '' ? __('Nothing matches') : __('Nothing damaged or lost yet') }}</p>
            <p class="max-w-xl text-lead leading-7 text-ink-soft">{{ $status !== '' ? __('Nothing damaged or lost matches this.') : __('When something in the store breaks, expires or goes missing, use “Damaged or lost” so the stock stays right.') }}</p>
        </div>
    @else
        <div class="overflow-x-auto md:-mx-6 md:-mb-6">
            <table class="w-full min-w-[52rem] border-collapse text-body" data-stack data-pin="1" dusk="write-offs-table">
                <thead>
                    <tr class="border-b border-line bg-surface-sunk text-left">
                        <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Number') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Date') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Items and why') }}</th>
                        @if (count($stores) > 1)
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Store') }}</th>
                        @endif
                        <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Value') }}</th>
                        <th class="t-overline px-4 py-3 text-ink-muted">{{ __('By') }}</th>
                        <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr wire:key="write-off-{{ $row->id }}" class="u-row border-b border-line-soft last:border-0">
                            <td class="t-num px-6 py-3 align-top whitespace-nowrap" data-cell="identity">
                                <span @class(['font-medium', 'text-ink' => ! $row->isReversed(), 'text-ink-muted line-through' => $row->isReversed()])>{{ $row->number }}</span>
                                @if ($row->attachment_path && ($url = $photoUrl($row)))
                                    <a href="{{ $url }}" target="_blank" rel="noopener" class="t-label ml-2 text-sm text-copper-text underline-offset-4 hover:underline">{{ __('Photo') }}</a>
                                @endif
                            </td>
                            <td class="t-num px-4 py-3 align-top whitespace-nowrap text-ink-soft" data-label="{{ __('Date') }}">{{ $row->entry_date->format('d/m/Y') }}</td>
                            <td class="px-4 py-3 align-top" data-label="{{ __('Items and why') }}">
                                <ul class="flex flex-col gap-1">
                                    @foreach ($row->lines->take(4) as $line)
                                        <li class="text-ink-soft">
                                            <span class="text-ink">{{ $line->variant->label() }} × <span class="t-num">{{ $trim($line->qty) }}</span> {{ $line->unit->code }}</span>
                                            @if ($line->reason)<span class="text-ink-muted"> · {{ $line->reason->name }}</span>@endif
                                        </li>
                                    @endforeach
                                    @if ($row->lines->count() > 4)
                                        <li class="t-overline text-ink-muted">{{ __('+:n more', ['n' => $row->lines->count() - 4]) }}</li>
                                    @endif
                                </ul>
                            </td>
                            @if (count($stores) > 1)
                                <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('Store') }}">{{ $row->store?->name }}</td>
                            @endif
                            <td class="t-num px-4 py-3 text-right align-top font-medium text-ink" data-label="{{ __('Value') }}">{{ $money($row->total_amount) }}</td>
                            <td class="px-4 py-3 align-top text-ink-soft" data-label="{{ __('By') }}">{{ $row->creator?->name ?? '—' }}</td>
                            <td class="px-6 py-3 align-top" data-label="{{ __('Status') }}">
                                @include('livewire.inventory.write-offs.status', ['row' => $row])
                                @if ($row->status === \App\Models\Inventory\StockEntry::REJECTED && $row->rejected_reason)
                                    <p class="pt-1 text-sm text-ink-soft">{{ $row->rejected_reason }}</p>
                                @elseif ($row->approved_by && $row->approver)
                                    <p class="pt-1 text-sm text-ink-muted">{{ __('Passed by :name', ['name' => $row->approver->name]) }}</p>
                                @endif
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
