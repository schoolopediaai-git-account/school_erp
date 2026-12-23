{{--
 | Entries (M19-24): every stock entry, newest first. Filters, then the list;
 | a row opens the entry in a drawer with its lines, who entered it, the bill,
 | and "Correct a mistake" - which never edits or deletes, it posts the
 | opposite entry and links the two (§2.8).
--}}
@php
    use App\Support\Fees\Money;

    $periods = ['today' => __('Today'), 'month' => __('This month'), 'all' => __('All dates'), 'custom' => __('Choose dates')];
    $tz = config('app.display_timezone', 'Asia/Kolkata');
    $trim = fn ($q) => str_contains((string) $q, '.') ? rtrim(rtrim((string) $q, '0'), '.') : (string) $q;
    $filtered = $type !== '' || $store !== null || trim($q) !== '' || $period !== 'month';
    [$rangeFrom, $rangeTo] = $range;
@endphp

<div class="flex flex-col gap-8">
    <x-page-header
        :title="__('All entries')"
        :subtitle="__('Everything that came in, went out, was sold, came back or moved between stores. A wrong entry is corrected, never deleted.')"
    >
        @can('inventory.entry')
            <x-slot:actions>
                <x-button href="{{ route('inventory.stock-in') }}" wire:navigate>{{ __('Stock in (Maal aaya)') }}</x-button>
                <x-button href="{{ route('inventory.stock-out') }}" wire:navigate variant="ghost">{{ __('Stock out (Maal diya)') }}</x-button>
            </x-slot:actions>
        @endcan
    </x-page-header>

    {{-- ----------------------------------------------------------- filters --}}
    <x-card :lift="false" tone="raised" accent="copper">
        <div class="flex flex-wrap items-start gap-4">
            <div class="w-full sm:w-64">
                <x-form.field name="q" type="search" :label="__('Search')" :helper="__('Entry number, shop, bill number or student')" wire:model.live.debounce.400ms="q" autocomplete="off" />
            </div>
            <div class="w-full sm:w-44">
                <x-form.select name="type" :label="__('Kind')" wire:model.live="type" :options="$types" :keyed="true" :placeholder="__('Every kind')" />
            </div>
            @if (count($stores) > 1)
                <div class="w-full sm:w-44">
                    <x-form.select name="store" :label="__('Store')" wire:model.live="store" :options="$stores" :keyed="true" :placeholder="__('Every store')" />
                </div>
            @endif
            <div class="w-full sm:w-44">
                <x-form.select name="period" :label="__('Dates')" wire:model.live="period" :options="$periods" :keyed="true" />
            </div>
            @if ($period === 'custom')
                <div class="w-full sm:w-44">
                    <x-form.date name="from" :label="__('From')" :value="$from" range="any" wire:model.live="from" />
                </div>
                <div class="w-full sm:w-44">
                    <x-form.date name="to" :label="__('To')" :value="$to" range="any" wire:model.live="to" />
                </div>
            @endif
        </div>

        @if ($filtered)
            <div class="mt-5 flex flex-wrap items-center gap-3 border-t border-line-soft pt-4">
                <x-button wire:click="clearFilters" variant="ghost" size="sm">{{ __('Clear filters') }}</x-button>
            </div>
        @endif
    </x-card>

    {{-- -------------------------------------------------------------- list --}}
    <x-card :lift="false" tone="raised" accent="copper" class="min-w-0">
        <div class="mb-5 flex flex-wrap items-end justify-between gap-3 border-b border-line-soft pb-4">
            <p class="text-lead text-ink">
                @if ($rangeFrom && $rangeTo)
                    {{ \Carbon\Carbon::parse($rangeFrom)->format('d/m/Y') }} – {{ \Carbon\Carbon::parse($rangeTo)->format('d/m/Y') }}
                @elseif ($rangeFrom)
                    {{ __('From :date', ['date' => \Carbon\Carbon::parse($rangeFrom)->format('d/m/Y')]) }}
                @elseif ($rangeTo)
                    {{ __('Up to :date', ['date' => \Carbon\Carbon::parse($rangeTo)->format('d/m/Y')]) }}
                @else
                    {{ __('All dates') }}
                @endif
                <span class="t-num ml-2 text-ink-muted">{{ trans_choice('{0}no entries|{1}1 entry|[2,*]:count entries', $entries->total(), ['count' => $entries->total()]) }}</span>
            </p>
            <div class="w-32"><x-rows-per-page /></div>
        </div>

        <div wire:loading.delay wire:target="q,type,store,period,from,to,perPage,clearFilters,gotoPage,nextPage,previousPage" class="t-overline pb-3 text-ink-muted">{{ __('Loading…') }}</div>

        @if ($entries->isEmpty())
            <div class="px-2 py-12 text-center">
                <p class="text-lead text-ink">{{ $filtered ? __('No entries match') : __('No entries this month') }}</p>
                <p class="mt-1 text-body text-ink-muted">
                    {{ $filtered ? __('Widen the dates or clear the filters.') : __('Entries appear here as stock comes in and goes out.') }}
                </p>
            </div>
        @else
            {{-- relative: the hidden "Actions" heading (sr-only, absolute) is measured
                 inside this box, not against the page - else the whole page scrolled sideways. --}}
            <div class="relative overflow-x-auto md:-mx-6 md:-mb-6">
                <table class="w-full min-w-[60rem] border-collapse text-body" data-stack data-pin="1" dusk="entries-table">
                    <thead>
                        <tr class="border-b border-line bg-surface-sunk text-left">
                            <th class="t-overline px-6 py-3 text-ink-muted">{{ __('Number') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Date') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Kind') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('From / to') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Payment') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Bill') }}</th>
                            @if (count($stores) > 1)
                                <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Store') }}</th>
                            @endif
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Items') }}</th>
                            <th class="t-overline px-4 py-3 text-right text-ink-muted">{{ __('Value') }}</th>
                            <th class="t-overline px-4 py-3 text-ink-muted">{{ __('Status') }}</th>
                            <th class="t-overline px-6 py-3 text-right text-ink-muted"><span class="sr-only">{{ __('Actions') }}</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $row)
                            <tr wire:key="entry-{{ $row->id }}" @class(['u-row border-b border-line-soft last:border-0', 'text-ink-muted' => $row->isReversed()])>
                                <td class="t-num px-6 py-3 whitespace-nowrap" data-cell="identity">
                                    <button type="button" wire:click="show({{ $row->id }})" @class(['font-medium underline-offset-4 hover:underline', 'text-ink' => ! $row->isReversed(), 'line-through' => $row->isReversed()])>{{ $row->number }}</button>
                                </td>
                                <td class="t-num px-4 py-3 whitespace-nowrap text-ink-soft" data-label="{{ __('Date') }}">{{ $row->entry_date->format('d/m/Y') }}</td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Kind') }}">{{ $row->typeLabel() }}</td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('From / to') }}">@include('livewire.inventory.entries.party', ['row' => $row])</td>
                                <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Payment') }}">@include('livewire.inventory.entries.payment', ['row' => $row])</td>
                                <td class="t-num px-4 py-3 text-ink-soft" data-label="{{ __('Bill') }}">{{ $row->bill_no ?? '—' }}</td>
                                @if (count($stores) > 1)
                                    <td class="px-4 py-3 text-ink-soft" data-label="{{ __('Store') }}">{{ $row->store?->name }}</td>
                                @endif
                                <td class="t-num px-4 py-3 text-right text-ink-soft" data-label="{{ __('Items') }}">{{ $row->lines_count }}</td>
                                <td class="t-num px-4 py-3 text-right font-medium text-ink" data-label="{{ __('Value') }}">{{ Money::rupees((float) $row->total_amount) }}</td>
                                <td class="px-4 py-3" data-label="{{ __('Status') }}">@include('livewire.inventory.entries.status', ['row' => $row])</td>
                                <td class="px-6 py-3 text-right whitespace-nowrap" data-cell="actions">
                                    <x-button wire:click="show({{ $row->id }})" variant="ghost" size="sm" :active="$open === $row->id">{{ __('Open') }}</x-button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($entries->hasPages())
            <div class="mt-6 overflow-x-auto border-t border-line-soft pt-5">{{ $entries->onEachSide(0)->links() }}</div>
        @endif
    </x-card>

    {{-- ---------------------------------------------------------- the entry --}}
    @if ($entry)
        @include('livewire.inventory.entries.drawer')
    @endif

    {{-- ------------------------------------------------ "Correct a mistake" --}}
    @if ($entry && $correcting)
        @include('livewire.inventory.entries.correct')
    @endif
</div>
