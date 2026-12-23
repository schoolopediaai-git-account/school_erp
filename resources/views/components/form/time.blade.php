@props([
    'name',
    'label',
    'helper' => null,
    'required' => false,
    // Label for a screen reader only, in a table cell (as on x-form.date).
    'hideLabel' => false,
    'placeholder' => '--:-- --',
])

@php
    /*
     | A time, picked on the clock face (resources/js/clock-picker.js), shown
     | as 10:00 AM (owner, 2026-12-07) in place of the browser's own box,
     | which follows the computer and often shows 24-hour time.
     |
     | The server still gets "HH:MM" in 24 hours. Bound to the Livewire
     | property named by wire:model; picking sets it without a request (as a
     | deferred wire:model would), so it goes with the next save. A value the
     | server changes (e.g. "Apply to all subjects") shows at once.
     */
    $model = $attributes->wire('model')->value();
    $hasError = $errors->has($name);
@endphp

<div
    x-data="clockPicker({ value: () => $wire.get(@js($model)) ?? '', onPick: (v) => $wire.set(@js($model), v, false) })"
    class="relative flex w-full flex-col gap-2"
    x-on:keydown.escape.window="open && close()"
    {{ $attributes->whereStartsWith('dusk') }}
>
    <label for="{{ $name }}-time" @class(['t-overline text-ink-muted', 'sr-only' => $hideLabel])>
        {{ $label }}
        @if ($required)<span class="text-error" aria-hidden="true">*</span>@endif
    </label>

    <button
        id="{{ $name }}-time"
        type="button"
        x-on:click="show()"
        :aria-expanded="open"
        aria-haspopup="dialog"
        @class([
            'u-underline group flex h-10 w-full items-center justify-between gap-1.5 border-b px-1 text-left transition-colors hover:border-copper',
            'border-error' => $hasError,
            'border-line-strong' => ! $hasError,
        ])
        :class="open && 'border-copper'"
    >
        <span class="t-num text-body whitespace-nowrap" :class="display12 ? 'text-ink' : 'text-line-strong'" x-text="display12 || @js($placeholder)"></span>
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" class="h-4 w-4 shrink-0 text-ink-muted group-hover:text-copper-text" aria-hidden="true">
            <circle cx="10" cy="10" r="7.5" /><path d="M10 5.5V10l3 2" />
        </svg>
    </button>

    @include('partials.clock-face', ['label' => $label])

    @if ($helper && ! $hasError)
        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error" role="alert">{{ $message }}</p>
    @enderror
</div>
