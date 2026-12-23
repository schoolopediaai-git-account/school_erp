@props([
    // A Guardian, or null when the parent is not recorded.
    'guardian',
    'size' => 'sm',
])

@php
    // A parent's face, like x-person-photo for students and staff: the photo
    // if there is one, else the default picture - never a broken image, even
    // when the file behind a recorded photo has gone missing.
    $box = [
        'xs' => 'h-8 w-8 text-sm',
        'sm' => 'h-11 w-11 text-body',
        'md' => 'h-20 w-20 text-xl',
    ][$size] ?? 'h-11 w-11 text-body';

    $name = $guardian?->name ?? '';

    // The file behind a recorded photo gone from the disk: the default
    // picture at once, without waiting on the browser (owner, 2026-12-12).
    $hasPhoto = $guardian?->hasPhoto()
        && rescue(fn () => \Illuminate\Support\Facades\Storage::disk($guardian->photo_disk)->exists($guardian->photo_path), false, false);
@endphp

<span {{ $attributes->merge(['class' => 'shrink-0 overflow-hidden border border-line bg-surface-sunk '.$box]) }}>
    @if ($hasPhoto)
        <img src="{{ $guardian->photoUrl() }}" alt="{{ $name }}" class="h-full w-full object-cover" loading="lazy" data-person-photo
            onerror="this.hidden = true; this.nextElementSibling.hidden = false">
        <x-photo-fallback hidden />
    @else
        <x-photo-fallback />
    @endif
</span>
