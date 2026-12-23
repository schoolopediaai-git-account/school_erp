{{-- The filters of Fee collection and Fee transactions. --}}
<x-filter-card :hint="$mode !== '' && $show !== 'receipts' ? __('Payment mode narrows receipts only - relief has no mode.') : null">
    <x-filter-card.field date>
        <x-form.date name="from" :label="__('From')" :value="$from" range="any" required wire:model.live="from" />
    </x-filter-card.field>
    <x-filter-card.field date>
        <x-form.date name="to" :label="__('To')" :value="$to" range="any" required wire:model.live="to" />
    </x-filter-card.field>
    <x-filter-card.field wide>
        <x-form.field
            name="search" :label="__('Search')" wire:model.live.debounce.400ms="search"
            placeholder="{{ __('Name or admission number') }}"
        />
    </x-filter-card.field>
    <x-filter-card.field>
        <x-form.select
            name="class" :label="__('Class')" wire:model.live="class"
            :options="$classes" :placeholder="__('All classes')"
        />
    </x-filter-card.field>
    {{-- A section belongs to a class, so it waits for one. --}}
    <x-filter-card.field>
        <x-form.select
            name="section" :label="__('Section')" wire:model.live="section"
            :options="$sections"
            :placeholder="$class ? __('All sections') : __('Pick a class first')"
            :disabled="! $class"
        />
    </x-filter-card.field>
    <x-filter-card.field>
        <x-form.select
            name="mode" :label="__('Payment mode')" wire:model.live="mode"
            :options="$modes" :keyed="true" :placeholder="__('Every mode')"
        />
    </x-filter-card.field>
    <x-filter-card.field>
        <x-form.select
            name="show" :label="__('Show')" wire:model.live="show"
            :options="$shows" :keyed="true" required
        />
    </x-filter-card.field>
    @if ($companies !== [])
        <x-filter-card.field>
            <x-form.select
                name="company" :label="__('School')" wire:model.live="company"
                :options="$companies" :keyed="true" :placeholder="__('All schools')" dusk="filter-company"
            />
        </x-filter-card.field>
    @endif

    <x-slot:footer>
        <x-form.checkbox name="cancelled" :label="__('Show cancelled receipts')" wire:model.live="cancelled" />
    </x-slot:footer>
</x-filter-card>
