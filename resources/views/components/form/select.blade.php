@props([
    'name',
    'label',
    'options' => [],
    'placeholder' => null,
    'helper' => null,
    'required' => false,
    'searchThreshold' => 8,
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
    $isList = array_is_list($options);
@endphp

<div
    class="flex w-full flex-col gap-2"
    x-data="searchableSelect({ placeholder: @js($placeholder), searchThreshold: @js((int) $searchThreshold) })"
    @keydown.escape.stop="close()"
    @click.outside="close()"
>
    <label id="{{ $fieldId }}-label" class="t-overline text-ink-muted">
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
        {{ $attributes }}
    >
        <option value="">{{ $placeholder }}</option>
        @foreach ($options as $optionValue => $optionLabel)
            <option value="{{ $isList ? $optionLabel : $optionValue }}">{{ $optionLabel }}</option>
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
            @class([
                'u-input flex items-center justify-between gap-2 text-left',
                'border-error' => $hasError,
            ])
        >
            <span
                class="truncate"
                :class="selectedLabel ? 'text-ink' : 'text-line-strong'"
                x-text="selectedLabel || placeholder"
            ></span>

            <svg viewBox="0 0 12 8" fill="none" stroke="currentColor" stroke-width="1.5" class="h-2 w-3 shrink-0 text-ink-muted" aria-hidden="true">
                <path d="M1 1.5 6 6.5l5-5" />
            </svg>
        </button>

        {{-- Separation is a border, never a shadow (ADR-016). --}}
        <div
            x-show="open"
            x-cloak
            x-transition.opacity.duration.100ms
            class="absolute top-full left-0 z-40 mt-1 flex w-full min-w-[14rem] flex-col border border-line-strong bg-surface-raised"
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
                        class="w-full border-0 bg-transparent px-1 py-1 text-[15px] text-ink outline-none placeholder:text-line-strong"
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
                            class="flex w-full items-center justify-between gap-3 px-3 py-2.5 text-left text-[15px] transition-colors"
                            :class="{
                                'bg-copper text-ink-invert': option.value === value,
                                'bg-surface-sunk text-ink': option.value !== value && index === active,
                                'text-ink-soft': option.value !== value && index !== active,
                            }"
                        >
                            <span class="truncate" x-text="option.label"></span>
                            <span x-show="option.value === value" class="t-overline shrink-0" aria-hidden="true">&check;</span>
                        </button>
                    </li>
                </template>

                {{-- An empty result says what happened, not nothing at all. --}}
                <template x-if="filtered.length === 0">
                    <li class="px-3 py-4 text-[15px] text-ink-muted">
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
        <p class="font-mono text-[11px] leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p class="font-mono text-[11px] leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</div>
