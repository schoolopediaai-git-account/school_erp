@props([
    // A Guardian, or null when the parent is not recorded.
    'guardian',
    'size' => 'sm',
])

@php
    // A parent's face, like x-person-photo for students and staff: the photo
    // if there is one, else their initial - never a broken image.
    $box = [
        'xs' => 'h-8 w-8 text-sm',
        'sm' => 'h-11 w-11 text-body',
        'md' => 'h-20 w-20 text-xl',
    ][$size] ?? 'h-11 w-11 text-body';

    $name = $guardian?->name ?? '';
@endphp

<span {{ $attributes->merge(['class' => 'shrink-0 overflow-hidden border border-line bg-surface-sunk '.$box]) }}>
    @if ($guardian?->hasPhoto())
        <img src="{{ $guardian->photoUrl() }}" alt="{{ $name }}" class="h-full w-full object-cover" loading="lazy">
    @else
        <span class="grid h-full w-full place-items-center font-medium text-ink-muted" aria-hidden="true">
            {{ str($name ?: '?')->substr(0, 1)->upper() }}
        </span>
    @endif
</span>
