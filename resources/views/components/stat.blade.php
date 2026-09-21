@props([
    'label',
    'value',
    'meta' => null,
    'status' => null,
    'accent' => 'copper',
    'icon' => null,
    // 0-100. A thin bar under the figure, for a value that is a share of a whole.
    'progress' => null,
    // Position in a row of tiles, so their bars grow in one after another.
    'index' => 0,
    // The page behind the figure. The whole tile becomes the link; null for a
    // person who may not open that page, and the tile stays a plain figure.
    'href' => null,
])

@php
    // With an illustration in the bottom-right corner, the caption keeps to
    // the left of it so no word ever sits on the picture.
    $hasArt = $icon && str_contains((string) $attributes->get('class'), 'u-art');

    // Status colour never travels alone - it always ships with a text label,
    // because red and green are the same colour under deuteranopia.
    $statusClasses = [
        'ok' => 'bg-success-fill text-success',
        'warn' => 'bg-warning-fill text-warning',
        'danger' => 'bg-error-fill text-error',
    ];

    /*
     | Each accent brings its top rule, a wash of the same family that fades
     | across the tile from its top-left corner, and the icon square in that
     | colour - so a row of four still steps from amber down to ink.
     |
     | The tile itself is white (owner, 2026-09-14): a solid tint sat on the
     | tinted page in nearly its own colour and read as muddy. White with a
     | wash keeps the colour and lifts the tile off the page, in every theme
     | and in dark mode alike.
     */
    $accents = [
        'amber' => ['border-t-amber', 'var(--color-amber-fill)', 'bg-amber-fill'],
        'copper' => ['border-t-copper', 'var(--color-surface-tint)', 'bg-surface-tint'],
        'stone' => ['border-t-stone', 'var(--color-surface-sunk)', 'bg-surface-sunk'],
        'ink' => ['border-t-ink', 'var(--color-line-soft)', 'bg-line-soft'],
    ];

    [$rule, $wash, $chip] = $accents[$accent] ?? $accents['copper'];
@endphp

@php $tag = $href ? 'a' : 'div'; @endphp

<{{ $tag }} @if ($href)href="{{ $href }}" wire:navigate @endif{{ $attributes->merge([
    'class' => 'flex flex-col gap-5 border-t-[3px] bg-surface-raised px-6 py-7 '.$rule.($href ? ' cursor-pointer' : ''),
    'style' => "background-image: linear-gradient(135deg, {$wash} 0%, var(--color-surface-raised) 72%);",
]) }}>
    {{-- The tile's subject as an illustration, for the u-art hover: books
         and a cap on a students tile, a ticked month on attendance, coins on
         fees. Keyed by the tile's icon, so it never drifts from the subject. --}}
    @if ($hasArt)
        <x-tile-art :name="$icon" />
    @endif

    <div class="flex items-start justify-between gap-4">
        <p class="t-overline pt-1 text-ink-muted">{{ $label }}</p>

        @if ($icon)
            {{-- Icons are copper whatever the accent: amber on white is 1.9:1,
                 below the 3:1 a graphic needs. The square takes the accent. --}}
            <span class="flex h-10 w-10 shrink-0 items-center justify-center text-copper-text {{ $chip }}" aria-hidden="true">
                <x-nav-icon :name="$icon" />
            </span>
        @endif
    </div>

    {{-- Proportional figures: tabular digits look loose at display size. --}}
    <p class="t-figure leading-none font-medium tracking-[-0.01em] text-ink">{{ $value }}</p>

    @if ($progress !== null)
        <div class="h-1.5 w-full bg-surface-sunk" role="presentation">
            <div class="u-grow-x h-full bg-copper" style="width: {{ max(0, min(100, (int) $progress)) }}%; --i: {{ (int) $index }}"></div>
        </div>
    @endif

    @if ($meta)
        @if ($status)
            <span class="t-overline inline-flex w-fit items-center px-2 py-1 {{ $statusClasses[$status] ?? '' }}">
                {{ $meta }}
            </span>
        @else
            <p @class(['text-sm text-ink-soft', 'max-w-[62%] sm:max-w-[56%]' => $hasArt])>{{ $meta }}</p>
        @endif
    @endif
</{{ $tag }}>
