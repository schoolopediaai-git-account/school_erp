@props([
    'name',
    'label',
    'type' => 'text',
    'value' => null,
    'helper' => null,
    'required' => false,
    'autocomplete' => null,
    'autofocus' => false,
    // For a table cell whose column heading already names the field: the
    // label stays for a screen reader (as on x-form.select).
    'hideLabel' => false,
])

@php
    // Label, input, error and helper live in one component so a form can never
    // say "1 field is wrong" while no field is marked. ADR-016.
    // Reference .field: mono 10px / 0.1em label above an underlined input.
    $hasError = $errors->has($name);
    $describedBy = collect([
        $helper ? "{$name}-helper" : null,
        $hasError ? "{$name}-error" : null,
    ])->filter()->implode(' ');
@endphp

<div class="flex w-full flex-col gap-2">
    <label for="{{ $name }}" @class(['t-overline text-ink-muted', 'sr-only' => $hideLabel])>
        {{ $label }}
        @if ($required)
            <span class="text-error" aria-hidden="true">*</span>
        @endif
    </label>

    @if ($type === 'password')
        {{-- A password box has an eye to show what was typed (owner, 2026-10-16). --}}
        <div class="relative" data-password>
            <input
                id="{{ $name }}"
                name="{{ $name }}"
                type="{{ $type }}"
                value="{{ old($name, $value) }}"
                @if ($required) required @endif
                @if ($autofocus) autofocus @endif
                @if ($autocomplete) autocomplete="{{ $autocomplete }}" @endif
                @if ($hasError) aria-invalid="true" @endif
                @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
                {{ $attributes->merge(['class' => 'u-input pr-11']) }}
            />
            <button
                type="button"
                class="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-ink-muted hover:text-ink focus-visible:text-ink"
                data-password-toggle
                data-show-label="{{ __('Show password') }}"
                data-hide-label="{{ __('Hide password') }}"
                aria-label="{{ __('Show password') }}"
                aria-pressed="false"
                aria-controls="{{ $name }}"
                dusk="{{ $name }}-eye"
            >
                <svg data-eye="open" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                <svg data-eye="shut" class="hidden h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18"/><path d="M10.6 5.1A10.4 10.4 0 0 1 12 5c6.4 0 10 7 10 7a17.6 17.6 0 0 1-3.2 4.2"/><path d="M6.6 6.6C3.8 8.4 2 12 2 12s3.6 7 10 7a9.8 9.8 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>
            </button>
        </div>
    @else
        <input
            id="{{ $name }}"
            name="{{ $name }}"
            type="{{ $type }}"
            value="{{ old($name, $value) }}"
            @if ($required) required @endif
            @if ($autofocus) autofocus @endif
            @if ($autocomplete) autocomplete="{{ $autocomplete }}" @endif
            @if ($hasError) aria-invalid="true" @endif
            @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif
            {{ $attributes->merge(['class' => 'u-input']) }}
        />
    @endif

    @if ($helper && ! $hasError)
        <p id="{{ $name }}-helper" class="font-mono text-sm leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p id="{{ $name }}-error" class="font-mono text-sm leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</div>
