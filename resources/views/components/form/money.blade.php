@props([
    'name',
    'label',
    'helper' => null,
    'required' => false,
    // Label for a screen reader only, where the row already names the amount.
    'hideLabel' => false,
    // Painted after the figure: "per year", "one time".
    'suffix' => null,
    // What an empty box says - "Set an amount" where none is set yet.
    'placeholder' => '0',
])

@php
    // An amount in rupees: "₹" painted before the figure, never typed, and
    // the phone keypad's decimal pad on a phone. The figure is mono so a
    // column of amounts lines up. Same underline as every other field.
    $hasError = $errors->has($name);
    $id = str_replace('.', '-', $name);
@endphp

<div class="flex w-full flex-col gap-2">
    <label for="{{ $id }}" @class(['t-overline text-ink-muted', 'sr-only' => $hideLabel])>
        {{ $label }}
        @if ($required)<span class="text-error" aria-hidden="true">*</span>@endif
    </label>

    <div @class([
        'u-underline flex items-baseline gap-2 border-b',
        'border-line-strong' => ! $hasError,
        'border-error' => $hasError,
    ])>
        <span class="t-label shrink-0 pb-2 text-ink-muted" aria-hidden="true">₹</span>

        <input
            id="{{ $id }}"
            name="{{ $name }}"
            type="text"
            inputmode="decimal"
            autocomplete="off"
            placeholder="{{ $placeholder }}"
            @if ($required) required @endif
            @if ($hasError) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif
            {{ $attributes->merge(['class' => 'u-input t-num min-w-[5rem] flex-1 border-0']) }}
        />

        @if ($suffix)
            <span class="t-label shrink-0 pb-2 whitespace-nowrap text-ink-muted">{{ $suffix }}</span>
        @endif
    </div>

    @if ($helper && ! $hasError)
        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p id="{{ $id }}-error" class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</div>
