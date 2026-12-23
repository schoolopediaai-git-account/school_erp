@props([
    'prefix' => null,
    'label',
    'states' => [],
    'required' => false,
    // Where each part is bound, for a form whose keys are not
    // "{prefix}_line1" and so on - the student record's permanent_address,
    // permanent_city... Parts left out of the map are not drawn. Keys:
    // line1, locality, state, district, city, pin, country.
    'fields' => null,
    // Helper text under a part, keyed like `fields`.
    'helpers' => [],
])

@php
    // Mandatory component (PROJECT_PLAN.md 13.5): State -> District -> City -> PIN,
    // in that order, so each choice narrows the next. Ids come from the geography
    // tables; until those land the selects are populated by the parent.
    //
    // Kept as one component because an address split across a screen is how you
    // end up with a district that does not belong to its state.
    $fields ??= collect(['line1', 'locality', 'state', 'district', 'city', 'pin', 'country'])
        ->mapWithKeys(fn ($part) => [$part => $prefix.'_'.$part])->all();
@endphp

<fieldset class="col-span-full flex flex-col gap-6">
    <legend class="t-overline pb-4 text-ink-muted">{{ $label }}</legend>

    <div class="grid grid-cols-1 gap-x-8 gap-y-7 sm:grid-cols-2">
        @isset($fields['line1'])
            <div class="sm:col-span-2">
                <x-form.field
                    :name="$fields['line1']"
                    :label="__('House / flat number and street')"
                    :required="$required"
                    :helper="$helpers['line1'] ?? null"
                    wire:model="{{ $fields['line1'] }}"
                />
            </div>
        @endisset

        @isset($fields['locality'])
            <x-form.field
                :name="$fields['locality']"
                :label="__('Locality / landmark')"
                wire:model="{{ $fields['locality'] }}"
            />
        @endisset

        @isset($fields['state'])
            <x-form.select
                :name="$fields['state']"
                :label="__('State')"
                :options="$states"
                keyed
                :required="$required"
                wire:model.live="{{ $fields['state'] }}"
            />
        @endisset

        @isset($fields['district'])
            <x-form.field
                :name="$fields['district']"
                :label="__('District')"
                :required="$required"
                :helper="array_key_exists('district', $helpers) ? $helpers['district'] : __('Districts will be filtered by state once geography data lands')"
                wire:model="{{ $fields['district'] }}"
            />
        @endisset

        @isset($fields['city'])
            <x-form.field
                :name="$fields['city']"
                :label="__('City / town / village')"
                :required="$required"
                wire:model="{{ $fields['city'] }}"
            />
        @endisset

        @isset($fields['pin'])
            <x-form.field
                :name="$fields['pin']"
                :label="__('PIN code')"
                inputmode="numeric"
                maxlength="6"
                oninput="this.value = this.value.replace(/\D/g, '').slice(0, 6)"
                :required="$required"
                wire:model="{{ $fields['pin'] }}"
            />
        @endisset

        @isset($fields['country'])
            <x-form.field
                :name="$fields['country']"
                :label="__('Country')"
                wire:model="{{ $fields['country'] }}"
            />
        @endisset
    </div>
</fieldset>
