@props([
    'name',
    'label',
    // id => label, from the school's own records - never a hard-coded list.
    'options' => [],
    'placeholder' => null,
    // The label still exists for a screen reader when the row already says it.
    'hideLabel' => false,
    // "Select all" over the list: a first setup adds every class at once.
    'allLabel' => null,
    // A filter: each tick asks the screen again (debounced), rather than waiting for a button.
    'live' => false,
])

@php
    /*
     | A dropdown of tick boxes: pick several, then the button beside it acts
     | on all of them (Fee setup's "Add class"). The ticks bind straight to
     | the screen's array property through the wire:model given here, so a
     | tick costs no request; the button that uses them does.
     |
     | Same face as x-form.select - an underlined trigger, a bordered list
     | under it - so it reads as a dropdown, not a new kind of control.
     */
    $model = $attributes->wire('model')->value();
    $fieldId = str($name)->replace('.', '-')->toString();
    $placeholder ??= __('Choose');
    $allLabel ??= __('Select all');
@endphp

<div
    class="relative flex w-full flex-col gap-2"
    x-data="{
        open: false,
        count: 0,
        recount() { this.count = this.$refs.list.querySelectorAll('input[type=checkbox]:checked').length },
        all() {
            const boxes = [...this.$refs.list.querySelectorAll('input[type=checkbox]')];
            const on = boxes.some((b) => ! b.checked);
            boxes.forEach((b) => { if (b.checked !== on) { b.checked = on; b.dispatchEvent(new Event('change', { bubbles: true })); } });
            this.recount();
        },
    }"
    x-init="$nextTick(() => recount())"
    @click.outside="open = false"
    @keydown.escape.stop="open = false; $refs.trigger.focus()"
    {{ $attributes->whereStartsWith('dusk') }}
>
    <span id="{{ $fieldId }}-label" @class(['t-overline text-ink-muted', 'sr-only' => $hideLabel])>{{ $label }}</span>

    <button
        type="button"
        x-ref="trigger"
        @click="open = ! open; if (open) $nextTick(() => $refs.list.querySelector('input')?.focus())"
        @keydown.arrow-down.prevent="open = true; $nextTick(() => $refs.list.querySelector('input')?.focus())"
        aria-haspopup="true"
        :aria-expanded="open"
        aria-controls="{{ $fieldId }}-list"
        aria-labelledby="{{ $fieldId }}-label {{ $fieldId }}-value"
        class="u-input flex items-center justify-between gap-2 text-left"
        data-multi-pick-trigger
    >
        <span
            id="{{ $fieldId }}-value"
            class="truncate"
            :class="count ? 'text-ink' : 'text-line-strong'"
            x-text="count === 0 ? @js($placeholder) : (count === 1 ? @js(__('1 ticked')) : @js(__(':count ticked')).replace(':count', count))"
        >{{ $placeholder }}</span>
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
        id="{{ $fieldId }}-list"
    >
        @if (count($options) > 1)
            <div class="border-b border-line-soft p-2">
                <button type="button" @click="all()" class="t-overline px-1 text-copper-text hover:text-copper" data-multi-pick-all>{{ $allLabel }}</button>
            </div>
        @endif
        <div x-ref="list" class="max-h-64 overflow-y-auto py-1" role="group" aria-labelledby="{{ $fieldId }}-label">
            @foreach ($options as $value => $optionLabel)
                <label class="flex cursor-pointer items-center gap-3 px-3 py-2.5 text-body text-ink-soft transition-colors hover:bg-surface-sunk hover:text-ink" wire:key="{{ $fieldId }}-{{ $value }}">
                    <input
                        type="checkbox"
                        value="{{ $value }}"
                        @if ($model) @if ($live) wire:model.live.debounce.400ms="{{ $model }}" @else wire:model="{{ $model }}" @endif @endif
                        @change="recount()"
                        class="h-4 w-4 shrink-0 accent-copper"
                        data-multi-pick-option="{{ $value }}"
                    />
                    <span class="truncate">{{ $optionLabel }}</span>
                </label>
            @endforeach
        </div>
    </div>
</div>
