@props([
    'prefix',
    'label',
    'states' => [],
    'required' => false,
])

@php
    // Mandatory component (PROJECT_PLAN.md 13.5): State -> District -> City -> PIN,
    // in that order, so each choice narrows the next. Ids come from the geography
    // tables; until those land the selects are populated by the parent.
    //
    // Kept as one component because an address split across a screen is how you
    // end up with a district that does not belong to its state.
@endphp

<fieldset class="col-span-full flex flex-col gap-6">
    <legend class="t-overline pb-4 text-ink-muted">{{ $label }}</legend>

    <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
        <div class="sm:col-span-2">
            <x-form.field
                :name="$prefix.'_line1'"
                :label="__('House / flat number and street')"
                :required="$required"
                wire:model="{{ $prefix }}_line1"
            />
        </div>

        <x-form.field
            :name="$prefix.'_locality'"
            :label="__('Locality / landmark')"
            wire:model="{{ $prefix }}_locality"
        />

        <x-form.select
            :name="$prefix.'_state'"
            :label="__('State')"
            :options="$states"
            :required="$required"
            wire:model.live="{{ $prefix }}_state"
        />

        <x-form.field
            :name="$prefix.'_district'"
            :label="__('District')"
            :required="$required"
            :helper="__('Districts will be filtered by state once geography data lands')"
            wire:model="{{ $prefix }}_district"
        />

        <x-form.field
            :name="$prefix.'_city'"
            :label="__('City / town / village')"
            :required="$required"
            wire:model="{{ $prefix }}_city"
        />

        <x-form.field
            :name="$prefix.'_pin'"
            :label="__('PIN code')"
            inputmode="numeric"
            maxlength="6"
            oninput="this.value = this.value.replace(/\D/g, '').slice(0, 6)"
            :required="$required"
            wire:model="{{ $prefix }}_pin"
        />

        <x-form.field
            :name="$prefix.'_country'"
            :label="__('Country')"
            wire:model="{{ $prefix }}_country"
        />
    </div>
</fieldset>
