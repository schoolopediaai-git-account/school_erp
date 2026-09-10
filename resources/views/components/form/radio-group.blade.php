@props(['name', 'label', 'options' => [], 'required' => false, 'helper' => null])

@php
    // See <x-form.select>: a list uses its values, a map uses its keys.
    $isList = array_is_list($options);
@endphp

{{-- Two or three short choices read faster as radios than as a select, and on a
     phone they save a tap. More than three, use a select. --}}
<fieldset class="flex w-full flex-col gap-2">
    <legend class="t-overline text-ink-muted">
        {{ $label }}
        @if ($required)<span class="text-error" aria-hidden="true">*</span>@endif
    </legend>

    <div class="flex flex-wrap gap-x-6 gap-y-2 pt-1">
        @foreach ($options as $value => $optionLabel)
            <label class="flex items-center gap-2 text-[15px] text-ink">
                <input
                    type="radio"
                    name="{{ $name }}"
                    value="{{ $isList ? $optionLabel : $value }}"
                    {{ $attributes->merge(['class' => 'h-4 w-4 accent-copper']) }}
                />
                <span>{{ $optionLabel }}</span>
            </label>
        @endforeach
    </div>

    @if ($helper)
        <p class="font-mono text-[10px] leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p class="font-mono text-[10px] leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</fieldset>
