@props([
    'name',
    'label',
    'type' => 'text',
    'value' => null,
    'helper' => null,
    'required' => false,
    'autocomplete' => null,
    'autofocus' => false,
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
    <label for="{{ $name }}" class="t-overline text-ink-muted">
        {{ $label }}
        @if ($required)
            <span class="text-error" aria-hidden="true">*</span>
        @endif
    </label>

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

    @if ($helper && ! $hasError)
        <p id="{{ $name }}-helper" class="font-mono text-[10px] leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p id="{{ $name }}-error" class="font-mono text-[10px] leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</div>
