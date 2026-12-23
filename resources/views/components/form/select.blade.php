@props([
    'name',
    'label',
    'options' => [],
    'placeholder' => null,
    'helper' => null,
    'required' => false,
    'searchThreshold' => 8,
    // The label still exists for a screen reader, but a table column heading
    // already says what the field is.
    'hideLabel' => false,
    // true: the keys are the values, even when they happen to run 0, 1, 2
    // (a "0 = whole class" option followed by section 1). null: guess.
    'keyed' => null,
    // What is chosen now, for a select that saves through an action
    // (wire:change) rather than binding to a property. With wire:model the
    // binding says it and this stays null.
    'selected' => null,
    // Disables the control somebody can actually see, as well as the real one
    // underneath it - a field that looks live and refuses to open is worse
    // than one that says it is closed.
    'disabled' => false,
    // The school list the options come from (`religion`, `designation`): a
    // "+ Add to Religions" link opens a popup that adds a value and selects
    // it here (App\Livewire\Settings\QuickLookup) - for somebody who may add
    // to the lists, on a list the school manages.
    'lookup' => null,
    // false: still takes a value added from another field of the same list,
    // but draws no "+ Add" link of its own - for a list of rows that share one.
    'quickAdd' => true,
    // What the options are keyed by: 'code' (most lists) or 'id' (a select
    // that saves the list row's id, like a student's Stream) - so a value
    // added from the popup lands with the right key.
    'lookupKey' => 'code',
])

@php
    /*
     | Every select in this app is searchable (PROJECT_PLAN.md 13.5). An ERP is
     | full of long controlled lists, and scrolling a native dropdown to find
     | "Uttarakhand" is slower than typing "utt".
     |
     | The real <select> below stays in the DOM and keeps wire:model, so Livewire
     | binding is untouched and no call site had to change. The visible control
     | is layered on top and writes through it.
     |
     | A search box over three choices is noise, so it appears once the list is
     | long enough to need it - pass search-threshold="0" to force it on.
     */
    $hasError = $errors->has($name);
    $fieldId = str($name)->replace('.', '-')->toString();
    $placeholder ??= __('Select');

    /*
     | A plain list (['A', 'B']) uses its values; a map (id => label) uses its
     | keys. Testing is_int() on the key gets a pluck('name', 'id') map wrong -
     | the id looks like a list index, so the option carries the label as its
     | value and nothing ever matches the model. That bug shipped once.
     */
    $isList = $keyed === null ? array_is_list($options) : ! $keyed;

    $lookupList = $lookup ? (\App\Livewire\Settings\LookupMaster::types()[$lookup] ?? null) : null;
    $quickAdd = $quickAdd && $lookupList !== null && ! $disabled && \App\Livewire\Settings\QuickLookup::canAdd($lookup);
@endphp

<div
    class="flex w-full flex-col gap-2"
    x-data="searchableSelect({ placeholder: @js($placeholder), searchThreshold: @js((int) $searchThreshold), lookup: @js($lookup), lookupKey: @js($lookupKey), origin: @js($fieldId) })"
    @keydown.escape.stop="close()"
    @if ($lookup) x-on:lookup-added.window="lookupAdded($event.detail)" @endif
    @click.outside="close()"
>
    <label id="{{ $fieldId }}-label" @class(['t-overline text-ink-muted', 'sr-only' => $hideLabel])>
        {{ $label }}
        @if ($required)<span class="text-error" aria-hidden="true">*</span>@endif
    </label>

    {{-- The real control. Hidden from view and from assistive tech, because the
         combobox below speaks for it - offering both would announce twice. --}}
    <select
        x-ref="native"
        id="{{ $name }}"
        name="{{ $name }}"
        tabindex="-1"
        aria-hidden="true"
        class="sr-only"
        @disabled($disabled)
        {{ $attributes }}
    >
        <option value="">{{ $placeholder }}</option>
        @foreach ($options as $optionValue => $optionLabel)
            @php($thisValue = $isList ? $optionLabel : $optionValue)
            <option
                value="{{ $thisValue }}"
                @selected($selected !== null && (string) $thisValue === (string) $selected)
            >{{ $optionLabel }}</option>
        @endforeach
    </select>

    <div class="relative">
        <button
            type="button"
            x-ref="trigger"
            @click="toggle()"
            @keydown.enter.prevent="toggle()"
            @keydown.space.prevent="toggle()"
            @keydown.arrow-down.prevent="show()"
            @keydown="onTriggerKey($event)"
            role="combobox"
            aria-haspopup="listbox"
            :aria-expanded="open"
            aria-controls="{{ $fieldId }}-listbox"
            aria-labelledby="{{ $fieldId }}-label"
            @if ($hasError) aria-invalid="true" @endif
            @disabled($disabled)
            @class([
                'u-input flex items-center justify-between gap-2 text-left',
                'border-error' => $hasError,
                'cursor-not-allowed opacity-50' => $disabled,
            ])
        >
            <span
                class="truncate capitalize"
                :class="selectedLabel ? 'text-ink' : 'text-line-strong'"
                x-text="selectedLabel || placeholder"
            ></span>

            <svg viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.5" class="h-2 w-3 shrink-0 text-ink-muted" aria-hidden="true">
                <path d="M1 1.5 6 6.5l5-5" />
            </svg>
        </button>

        {{-- Separation is a border, never a shadow (ADR-016). Fixed, placed
             from the button (searchable-select.js place()): a table's
             overflow-x-auto wrapper would clip an absolute list. --}}
        <div
            x-ref="panel"
            x-show="open"
            x-cloak
            x-transition.opacity.duration.100ms
            :style="panelStyle"
            class="fixed z-40 flex min-w-[14rem] flex-col border border-line-strong bg-surface-raised"
        >
            <template x-if="showSearch">
                <div class="border-b border-line-soft p-2">
                    <input
                        x-ref="search"
                        x-model="query"
                        @keydown.arrow-down.prevent="move(1)"
                        @keydown.arrow-up.prevent="move(-1)"
                        @keydown.enter.prevent="choose()"
                        @keydown.tab="close()"
                        @input="active = 0"
                        type="text"
                        autocomplete="off"
                        placeholder="{{ __('Type to search') }}"
                        aria-label="{{ __('Search options') }}"
                        class="w-full border-0 bg-transparent px-1 py-1 text-body text-ink outline-none placeholder:text-line-strong"
                    />
                </div>
            </template>

            <ul
                x-ref="list"
                id="{{ $fieldId }}-listbox"
                role="listbox"
                class="max-h-64 overflow-y-auto py-1"
                @keydown.arrow-down.prevent="move(1)"
                @keydown.arrow-up.prevent="move(-1)"
            >
                <template x-for="(option, index) in filtered" :key="option.value">
                    <li>
                        <button
                            type="button"
                            role="option"
                            :aria-selected="option.value === value"
                            :data-active="index === active"
                            @click="select(option)"
                            @mouseenter="active = index"
                            class="flex w-full items-center justify-between gap-3 px-3 py-2.5 text-left text-body transition-colors"
                            :class="{
                                'bg-copper text-ink-invert': option.value === value,
                                'bg-surface-sunk text-ink': option.value !== value && index === active,
                                'text-ink-soft': option.value !== value && index !== active,
                            }"
                        >
                            <span class="truncate capitalize" x-text="option.label"></span>
                            <span x-show="option.value === value" class="t-overline shrink-0" aria-hidden="true">&check;</span>
                        </button>
                    </li>
                </template>

                {{-- An empty result says what happened, not nothing at all. --}}
                <template x-if="filtered.length === 0">
                    <li class="px-3 py-4 text-body text-ink-muted">
                        {{ __('Nothing matches') }} <span class="text-ink" x-text="'“' + query + '”'"></span>
                    </li>
                </template>
            </ul>

            @unless ($required)
                <template x-if="value">
                    <div class="border-t border-line-soft p-2">
                        <button type="button" @click="clear()" class="t-overline px-1 text-ink-muted hover:text-ink">
                            {{ __('Clear selection') }}
                        </button>
                    </div>
                </template>
            @endunless
        </div>
    </div>

    @if ($helper && ! $hasError)
        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror

    @if ($quickAdd)
        <button type="button" data-quick-add="{{ $fieldId }}"
            class="t-label self-start text-sm text-copper-text transition-colors duration-200 hover:text-copper"
            x-on:click="$dispatch('quick-lookup', { type: @js($lookup), origin: @js($fieldId) })">
            + {{ __('Add to :list', ['list' => __($lookupList)]) }}
        </button>
    @endif
</div>
