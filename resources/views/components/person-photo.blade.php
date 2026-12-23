@props([
    'person',
    'size' => 'sm',
])

@php
    /*
     | A face, wherever a person is named - student or staff (standing rule 6).
     |
     | One component so that uploading a photograph in the Documents tab shows
     | up everywhere at once - register, directory, profile, identity card,
     | attendance sheet, marksheet - instead of in whichever view remembered to
     | ask. It reads the same private-disk document as everything else; there is
     | no second copy of a photograph anywhere in this system.
     |
     | Falls back to the default picture (x-photo-fallback) - when nothing was
     | uploaded, and when a photograph's file has gone missing from the disk,
     | which the browser only finds out on loading it. A broken image icon in
     | a list of 800 people reads as a broken screen, not as a missing photo.
     */
    $box = [
        'xs' => 'h-8 w-8 text-sm',
        'sm' => 'h-11 w-11 text-body',
        'md' => 'h-20 w-20 text-xl',
        'lg' => 'h-36 w-28 text-3xl',
    ][$size] ?? 'h-11 w-11 text-body';

    $photo = $person->photo;
    $name = $person->fullName();

    // A record whose file is gone from the disk shows the default picture
    // straight away (owner, 2026-12-12) - no broken image, no name spilling
    // out of the box, even where the browser's onerror never runs.
    if ($photo && $photo->disk && $photo->path && ! rescue(fn () => \Illuminate\Support\Facades\Storage::disk($photo->disk)->exists($photo->path), false, false)) {
        $photo = null;
    }
@endphp

<span {{ $attributes->merge(['class' => 'shrink-0 overflow-hidden border border-line bg-surface-sunk '.$box]) }}>
    @if ($photo)
        <img
            src="{{ $photo->url() }}"
            alt="{{ $name }}"
            class="h-full w-full object-cover"
            loading="lazy"
            data-person-photo
            onerror="this.hidden = true; this.nextElementSibling.hidden = false"
        >
        <x-photo-fallback hidden />
    @else
        <x-photo-fallback />
    @endif
</span>
