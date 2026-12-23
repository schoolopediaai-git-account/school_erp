@props([
    'variant' => 'primary',
    'type' => 'button',
    'href' => null,
    'size' => 'md',
    'block' => false,
    // The thing this button opens is open right now - the row being edited,
    // the panel that is showing. Null for a plain action, which is most of
    // them; true or false for a button that toggles, so it announces as one.
    'active' => null,
])

@php
    // Reference .btn: mono uppercase 14px / 0.04em, 48px tall (36 small),
    // copper fill with a 1px copper border, sharp corners. No shadow at rest;
    // u-btn lifts it and adds one on hover. Every colour change on hover
    // transitions (u-btn), so nothing snaps.
    $base = 'u-btn t-label inline-flex items-center justify-center gap-5 border px-3 '
        . 'disabled:opacity-50 disabled:cursor-not-allowed';

    $sizes = [
        'sm' => 'h-9 gap-4',
        'md' => 'h-12',
    ];

    $variants = [
        // One primary per page.
        'primary' => 'u-btn-brand bg-copper text-ink-invert border-copper hover:bg-copper-deep hover:border-copper-deep',
        // Warms to the brand tint on hover, so a row of three reads as three
        // separate targets rather than one grey strip.
        'ghost' => 'u-btn-light bg-transparent text-ink border-line-strong hover:bg-surface-tint hover:border-copper hover:text-copper-text',
        // A ghost that deletes. Red at rest, not only on hover: a destructive button that looks like
        // Cancel until the pointer reaches it gets pressed as Cancel.
        'ghost-danger' => 'u-btn-light bg-transparent text-error border-error hover:bg-error-fill',
        // A second action in the brand colour beside the primary one - "Govt
        // pays (RTE)" next to "Collect & issue receipt" - outlined, so the two
        // never read as one button.
        'copper' => 'u-btn-light bg-transparent text-copper-text border-copper hover:bg-surface-tint hover:border-copper-deep hover:text-copper-deep',
        'invert' => 'u-btn-light bg-surface text-ink border-surface hover:bg-surface-tint hover:border-surface-tint',
        'danger' => 'bg-error text-ink-invert border-error hover:opacity-90',
    ];

    // Selected wears the primary's copper whatever the variant, the same way
    // the current page does in the sidebar.
    $activeClasses = 'u-btn-brand bg-copper text-ink-invert border-copper hover:bg-copper-deep hover:border-copper-deep';

    $classes = trim(implode(' ', [
        $base,
        $sizes[$size] ?? $sizes['md'],
        $active ? $activeClasses : ($variants[$variant] ?? $variants['primary']),
        $block ? 'w-full' : '',
    ]));
@endphp

@if ($href)
    <a href="{{ $href }}" @if ($active) aria-current="page" @endif {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</a>
@else
    <button type="{{ $type }}" @if ($active !== null) aria-pressed="{{ $active ? 'true' : 'false' }}" @endif {{ $attributes->merge(['class' => $classes]) }}>{{ $slot }}</button>
@endif
