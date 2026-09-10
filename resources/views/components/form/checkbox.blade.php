@props(['name', 'label', 'helper' => null])

<div class="flex w-full flex-col gap-1">
    <label class="flex items-start gap-3 text-[15px] leading-6 text-ink">
        <input
            type="checkbox"
            id="{{ $name }}"
            name="{{ $name }}"
            value="1"
            {{ $attributes->merge(['class' => 'mt-1 h-4 w-4 shrink-0 accent-copper']) }}
        />
        <span>{{ $label }}</span>
    </label>

    @if ($helper)
        <p class="pl-7 font-mono text-[10px] leading-4 tracking-[0.06em] text-ink-muted">{{ $helper }}</p>
    @endif

    @error($name)
        <p class="pl-7 font-mono text-[10px] leading-4 tracking-[0.06em] text-error">{{ $message }}</p>
    @enderror
</div>
