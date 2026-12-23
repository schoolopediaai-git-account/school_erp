{{--
 | The dates and the filters of a store report. Reports read on one day show
 | one "As on" date; reports of today only show none. Every dropdown comes
 | from the school's own tables (stores, categories, items, sizes).
--}}
<x-card :lift="false" tone="raised" accent="copper">
    <div class="flex flex-col gap-5">
        @if ($todayOnly)
            <p class="text-body text-ink-soft" data-dates="none">{{ __('This report shows today. Dates do not change it.') }}</p>
        @else
            <div class="flex flex-wrap items-end gap-4">
                @unless ($asOn)
                    <div class="w-full sm:w-44" wire:key="from-{{ $from }}">
                        <x-form.date name="from" :label="__('From')" :value="$from" wire:model.live="from" />
                    </div>
                @endunless
                <div class="w-full sm:w-44" wire:key="to-{{ $to }}">
                    <x-form.date name="to" :label="$asOn ? __('As on') : __('To')" :value="$to" wire:model.live="to" />
                </div>
                <div class="w-full sm:w-52" wire:key="month-{{ $month }}">
                    <x-form.select name="month" :label="__('Any month')" :options="$months" keyed :placeholder="__('Pick a month')" wire:model.live="month" />
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-2" role="group" aria-label="{{ __('Quick dates') }}">
                @foreach (['today' => __('Today'), 'month' => __('This month'), 'last-month' => __('Last month'), 'year' => __('This year')] as $pick => $label)
                    <x-button size="sm" variant="ghost" wire:click="quick('{{ $pick }}')" dusk="quick-{{ $pick }}">{{ $label }}</x-button>
                @endforeach
            </div>
            @if ($asOn)
                <p class="text-sm text-ink-muted">{{ __('Shows what the store held at the end of the As on day.') }}</p>
            @endif
        @endif

        <div class="grid grid-cols-1 gap-6 border-t border-line-soft pt-5 sm:grid-cols-2 lg:grid-cols-4">
            @if ($report === 'item')
                <div wire:key="item-pick">
                    <x-form.select name="item" :label="__('Item')" :options="$items" keyed :placeholder="__('Pick an item')" wire:model.live="item" />
                </div>
                @if ($sizes !== [])
                    <div wire:key="size-pick-{{ $item }}">
                        <x-form.select name="size" :label="__('Size')" :options="$sizes" keyed :placeholder="__('All sizes')" wire:model.live="size" />
                    </div>
                @endif
            @endif
            @if (count($stores) > 1)
                <div wire:key="store-pick">
                    <x-form.select name="store" :label="__('Store')" :options="$stores" keyed :placeholder="__('All stores')" wire:model.live="store" />
                </div>
            @endif
            @if ($usesCategory)
                <div wire:key="category-pick">
                    <x-form.select name="category" :label="__('Category')" :options="$categories" keyed :placeholder="__('All categories')" wire:model.live="category" />
                </div>
            @endif
            @if ($report === 'idle')
                <div wire:key="days-pick">
                    <x-form.select name="days" :label="__('Not moved for')" :options="$dayOptions" keyed wire:model.live="days" />
                </div>
            @endif
            @if ($hasFilters)
                <div class="flex items-end pb-1">
                    <x-button variant="ghost" size="sm" wire:click="clearFilters">{{ __('Clear filters') }}</x-button>
                </div>
            @endif
        </div>
    </div>
</x-card>
