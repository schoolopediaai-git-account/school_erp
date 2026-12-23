@props([
    'name',
    'label' => null,
    'options' => [],
    // Whether the address has a state yet. Districts belong to a state, so
    // without one there is nothing honest to offer.
    'stateChosen' => false,
    'required' => false,
    'helper' => null,
    // The Livewire call that adds the typed name, e.g. "addDistrict('permanent')".
    'addAction' => null,
    // The property the typed name binds to, e.g. "newDistrict.permanent" - also
    // the error key a refusal is reported under.
    'newModel' => null,
])

@php
    /*
     | District: a select filled from the chosen state (App\Services\
     | DistrictService), with "+ Add a district" under it for a village-level
     | district the built-in list does not carry yet.
     |
     | The add row is inline rather than a popup: a district belongs to the
     | state chosen just above it, and keeping the row next to that state makes
     | it obvious where the new name goes.
     |
     | Adding is Master lists' Add (settings.lists:add) - the same permission the
     | "+ Add to" link under a school-list select checks - so whoever may grow
     | one list may grow this one.
     */
    $label ??= __('District');
    $fieldId = str($name)->replace('.', '-')->toString();
    $newId = $newModel ? str($newModel)->replace('.', '-')->toString() : null;
    $canAdd = $stateChosen && $addAction && $newModel
        && \Illuminate\Support\Facades\Gate::allows('settings.lists:add');
@endphp

<div
    class="flex w-full flex-col gap-2"
    x-data="{ adding: false, open() { this.adding = true; this.$nextTick(() => this.$refs.newName?.focus()) } }"
    x-on:district-added.window="if ($event.detail.field === @js($name)) adding = false"
>
    <x-form.select
        :name="$name"
        :label="$label"
        :options="$options"
        keyed
        :required="$required"
        :helper="$helper"
        :disabled="! $stateChosen"
        :placeholder="$stateChosen ? __('Choose the district') : __('Choose the state first')"
        {{ $attributes }}
    />

    @if ($canAdd)
        <button
            type="button"
            x-show="! adding"
            x-on:click="open()"
            data-add-district="{{ $fieldId }}"
            class="t-label self-start text-sm text-copper-text transition-colors duration-200 hover:text-copper"
        >
            + {{ __('Add a district') }}
        </button>

        {{-- wire:ignore.self: a redraw (a refused name) would put x-cloak back
             on the open row and hide it; its children still update. --}}
        <div x-show="adding" x-cloak wire:ignore.self class="flex flex-col gap-2 border-l-[3px] border-l-copper pl-3">
            <label for="{{ $newId }}" class="t-overline text-ink-muted">{{ __('New district') }}</label>

            {{-- Same line on a desk, stacked on a phone where three controls
                 side by side would each be too narrow to tap. --}}
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-3">
                <input
                    id="{{ $newId }}"
                    x-ref="newName"
                    type="text"
                    maxlength="100"
                    autocomplete="off"
                    wire:model="{{ $newModel }}"
                    wire:keydown.enter.prevent="{{ $addAction }}"
                    x-on:keydown.escape.stop.prevent="adding = false"
                    @error($newModel) aria-invalid="true" aria-describedby="{{ $newId }}-error" @enderror
                    class="u-input min-w-0 sm:flex-1"
                />

                <div class="flex gap-2">
                    <x-button size="sm" wire:click="{{ $addAction }}" wire:loading.attr="disabled" wire:target="{{ $addAction }}">
                        <span wire:loading.remove wire:target="{{ $addAction }}">{{ __('Add') }}</span>
                        <span wire:loading wire:target="{{ $addAction }}">{{ __('Adding…') }}</span>
                    </x-button>
                    <x-button size="sm" variant="ghost" x-on:click="adding = false">{{ __('Cancel') }}</x-button>
                </div>
            </div>

            @error($newModel)
                <p id="{{ $newId }}-error" class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
            @enderror
        </div>
    @endif
</div>
