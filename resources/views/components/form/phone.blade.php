@props([
    'name',
    'label',
    'helper' => null,
    'required' => false,
    // Label for a screen reader only, in a table cell (as on x-form.select).
    'hideLabel' => false,
])

@php
    // Mandatory component (PROJECT_PLAN.md 13.5): ten digits typed, "+91"
    // painted. The user never types a country code and never sees a format
    // error for typing spaces - the input rejects non-digits outright.
    $hasError = $errors->has($name);
@endphp

<div class="flex w-full flex-col gap-2">
    <label for="{{ $name }}" @class(['t-overline text-ink-muted', 'sr-only' => $hideLabel])>
        {{ $label }}
        @if ($required)<span class="text-error" aria-hidden="true">*</span>@endif
    </label>

    <div @class([
        'u-underline flex items-baseline gap-3 border-b',
        'border-line-strong' => ! $hasError,
        'border-error' => $hasError,
    ])>
        <span class="t-label shrink-0 pb-2 text-ink-muted" aria-hidden="true">+91</span>

        <input
            id="{{ $name }}"
            name="{{ $name }}"
            type="tel"
            inputmode="numeric"
            autocomplete="tel-national"
            maxlength="10"
            pattern="[6-9][0-9]{9}"
            placeholder="98765 43210"
            oninput="this.value = this.value.replace(/\D/g, '').slice(0, 10)"
            @if ($required) required @endif
            @if ($hasError) aria-invalid="true" @endif
            {{ $attributes->merge(['class' => 'u-input border-0 tracking-[0.04em]']) }}
        />
    </div>

    @if ($helper && ! $hasError)
        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</div>
