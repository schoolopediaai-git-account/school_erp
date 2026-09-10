@props([
    'name',
    'label',
    'rows' => 3,
    'helper' => null,
    'required' => false,
])

@php
    $hasError = $errors->has($name);
@endphp

<div class="flex w-full flex-col gap-2">
    <label for="{{ $name }}" class="t-overline text-ink-muted">
        {{ $label }}
        @if ($required)<span class="text-error" aria-hidden="true">*</span>@endif
    </label>

    <textarea
        id="{{ $name }}"
        name="{{ $name }}"
        rows="{{ $rows }}"
        @if ($required) required @endif
        @if ($hasError) aria-invalid="true" @endif
        {{ $attributes->merge(['class' => 'u-input u-textarea']) }}
    ></textarea>

    @if ($helper && ! $hasError)
        <p class="font-mono text-[10px] leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p class="font-mono text-[10px] leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</div>
